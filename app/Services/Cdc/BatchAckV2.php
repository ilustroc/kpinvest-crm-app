<?php

namespace App\Services\Cdc;

use PDO;
use RuntimeException;

/** Additive administration of the Rust-approved ACK contract, independent of CDC v1. */
final class BatchAckV2
{
    public const NAME = 'crm_sync_ack_batch_v2';

    private const PILOT = 'u480021566_prueba';

    private const FIXTURE = 'kp_crm_cdc_testing';

    private string $database;

    public function __construct(private readonly PDO $pdo, string $expectedDatabase, string $environment)
    {
        if ($expectedDatabase !== self::PILOT && ! ($expectedDatabase === self::FIXTURE && in_array($environment, ['local', 'testing'], true))) {
            throw new RuntimeException('ACK v2 autorizado únicamente en el piloto o la prueba local desechable.');
        }
        $this->database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($this->database !== $expectedDatabase) {
            throw new RuntimeException('La conexión no apunta a la base ACK v2 solicitada.');
        }
    }

    public function diagnose(): array
    {
        $version = (string) $this->pdo->query('SELECT VERSION()')->fetchColumn();
        $account = (string) $this->pdo->query('SELECT CURRENT_USER()')->fetchColumn();
        $grants = array_map(static fn ($row) => (string) array_values($row)[0], $this->pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_ASSOC));
        $routine = $this->routine();
        $v1 = (int) $this->pdo->query("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()
            AND ROUTINE_TYPE='PROCEDURE' AND ROUTINE_NAME='crm_sync_ack_v1'")->fetchColumn() === 1;
        $tables = $this->pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('crm_sync_state','crm_sync_dirty')")->fetchAll(PDO::FETCH_COLUMN);
        $required = [
            ['CREATE ROUTINE', null], ['CREATE TEMPORARY TABLES', null],
            ['SELECT', 'crm_sync_state'], ['SELECT', 'crm_sync_dirty'], ['DELETE', 'crm_sync_dirty'],
        ];
        $missing = [];
        foreach ($required as [$privilege, $table]) {
            if (! $this->hasGrant($grants, $privilege, $table)) {
                $missing[] = $privilege.' ON '.($table ?? $this->database);
            }
        }
        preg_match('/^(\d+\.\d+\.\d+)-MariaDB/', $version, $versionParts);
        $versionReady = isset($versionParts[1]) && version_compare($versionParts[1], '11.8.9', '>=');
        $installed = $routine !== null;
        $compatible = $installed && $this->matches($routine, $account);

        return [
            'database' => $this->database,
            'version' => $version,
            'account' => $account,
            'version_ready' => $versionReady,
            'cdc_v1_present' => $v1,
            'cdc_tables_present' => count($tables) === 2,
            'missing_install_privileges' => $missing,
            'installed' => $installed,
            'compatible' => $compatible,
            'definer' => $routine['DEFINER'] ?? null,
            'security_type' => $routine['SECURITY_TYPE'] ?? null,
            'consumer_execute_grant' => 'GRANT EXECUTE ON PROCEDURE `'.$this->database.'`.`'.self::NAME.'` TO <consumer_account>;',
            'rollback_privilege' => $this->hasGrant($grants, 'ALTER ROUTINE'),
            'owner_execute_privilege' => $this->hasGrant($grants, 'EXECUTE'),
            'ready_to_install' => $versionReady && $v1 && count($tables) === 2 && $missing === [] && (! $installed || $compatible),
        ];
    }

    public function install(): array
    {
        return $this->withLock(function (): array {
            $diagnosis = $this->diagnose();
            if (! $diagnosis['ready_to_install']) {
                throw new RuntimeException('ACK v2: versión, permisos o definición incompatibles: '.json_encode($diagnosis, JSON_THROW_ON_ERROR));
            }
            if ($diagnosis['installed']) {
                return $diagnosis;
            }
            $sql = str_replace('__DEFINER__', $this->quotedAccount($diagnosis['account']), $this->template());
            // PDO::exec sends exactly one CREATE PROCEDURE. DELIMITER is a CLI directive.
            $this->pdo->exec($sql);
            $after = $this->diagnose();
            if (! $after['compatible']) {
                throw new RuntimeException('ACK v2 creado con definición inesperada; detener y revisar antes de usarlo.');
            }

            return $after;
        });
    }

    public function rollback(): array
    {
        return $this->withLock(function (): array {
            $diagnosis = $this->diagnose();
            if (! $diagnosis['installed']) {
                return $diagnosis;
            }
            if (! $diagnosis['compatible']) {
                throw new RuntimeException('ACK v2 difiere del contrato aprobado; no se elimina automáticamente.');
            }
            $grants = array_map(static fn ($row) => (string) array_values($row)[0], $this->pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_ASSOC));
            if (! $this->hasGrant($grants, 'ALTER ROUTINE')) {
                throw new RuntimeException('Falta ALTER ROUTINE para el rollback limitado de ACK v2.');
            }
            $this->pdo->exec('DROP PROCEDURE `'.self::NAME.'`');

            return $this->diagnose();
        });
    }

    private function withLock(callable $operation): array
    {
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('El DDL ACK v2 requiere una conexión sin transacción Laravel.');
        }
        $name = 'crm-cdc-v1:'.$this->database; // shared with existing CDC administrator
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Otra sesión administra CDC.');
        }
        try {
            return $operation();
        } finally {
            $unlock = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $unlock->execute([$name]);
        }
    }

    private function routine(): ?array
    {
        $query = $this->pdo->prepare("SELECT ROUTINE_DEFINITION, SECURITY_TYPE, DEFINER FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE' AND ROUTINE_NAME = ?");
        $query->execute([self::NAME]);

        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function matches(array $routine, string $account): bool
    {
        if ($routine['SECURITY_TYPE'] !== 'DEFINER' || $routine['DEFINER'] !== $account || $routine['ROUTINE_DEFINITION'] === null) {
            return false;
        }
        $expected = substr($this->template(), strpos($this->template(), 'main: BEGIN'));

        return $this->canonical($expected) === $this->canonical($routine['ROUTINE_DEFINITION']);
    }

    private function canonical(string $sql): string
    {
        $sql = preg_replace('/^\s*--[^\r\n]*$/m', '', $sql);
        $sql = preg_replace('/\s+/', ' ', (string) $sql);

        return trim((string) $sql);
    }

    private function template(): string
    {
        return trim((string) file_get_contents(base_path('resources/sql/cdc/crm_sync_ack_batch_v2.sql')));
    }

    private function quotedAccount(string $account): string
    {
        if (! preg_match('/^([A-Za-z0-9_]+)@([A-Za-z0-9_.%:-]+)$/', $account, $match)) {
            throw new RuntimeException('CURRENT_USER no se puede usar como definer explícito seguro.');
        }

        return '`'.$match[1].'`@`'.$match[2].'`';
    }

    private function hasGrant(array $grants, string $privilege, ?string $table = null): bool
    {
        foreach ($grants as $grant) {
            if (! preg_match('/^GRANT (.+) ON (.+) TO /i', $grant, $match)) {
                continue;
            }
            $scope = $match[2];
            $allowed = ['*.*', '`'.$this->database.'`.*', $this->database.'.*'];
            if ($table !== null) {
                $allowed[] = '`'.$this->database.'`.`'.$table.'`';
            }
            if (! in_array($scope, $allowed, true)) {
                continue;
            }
            if (str_contains($match[1], 'ALL PRIVILEGES') || preg_match('/(^|, )'.preg_quote($privilege, '/').'(, |$)/i', $match[1])) {
                return true;
            }
        }

        return false;
    }
}
