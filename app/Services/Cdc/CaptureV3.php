<?php

namespace App\Services\Cdc;

use PDO;
use RuntimeException;

final class CaptureV3
{
    public const TEST_DATABASE = 'kp_crm_cdc16_testing';

    public const PRODUCTION_DATABASE = 'u480021566_kpinvest_bd';

    public readonly string $database;

    public function __construct(private readonly PDO $pdo, string $database, string $environment, private readonly CaptureV3Schema $schema)
    {
        if (! in_array($database, ['u480021566_prueba', self::PRODUCTION_DATABASE], true)
            && ! ($database === self::TEST_DATABASE && in_array($environment, ['local', 'testing'], true))) {
            throw new RuntimeException('Base no autorizada para CDC-16.');
        }
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $database
            || ! str_contains((string) $pdo->query('SELECT VERSION()')->fetchColumn(), 'MariaDB')) {
            throw new RuntimeException('La sesión CDC-16 debe apuntar a la base MariaDB confirmada.');
        }
        $this->database = $database;
    }

    public function diagnose(): array
    {
        $schemaErrors = (new SchemaV3Audit($this->pdo, $this->schema))->differences();
        $missing = [];
        $drift = [];
        $presentTriggers = [];
        $tables = array_column($this->rows('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()'), 'ENGINE', 'TABLE_NAME');
        foreach (array_keys(CaptureV3Schema::TABLES) as $name) {
            if (! array_key_exists($name, $tables)) {
                $missing[] = $name;
            } elseif ($tables[$name] !== 'InnoDB' || ! $this->validControlTable($name)) {
                $drift[] = $name;
            }
        }
        $deployed = array_column($this->rows('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT, SQL_MODE
            FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()'), null, 'TRIGGER_NAME');
        $triggers = $this->schema->triggers();
        foreach ($deployed as $name => $actual) {
            if ((str_starts_with($name, 'crm_cdc_v3_') && ! isset($triggers[$name]))
                || isset(CaptureV3Schema::TABLES[$actual['EVENT_OBJECT_TABLE']])) {
                $drift[] = $name;
            }
        }
        foreach ($triggers as $name => [$table, $timing, $event, $body]) {
            if (! isset($deployed[$name])) {
                $missing[] = $name;

                continue;
            }
            $presentTriggers[] = $name;
            $actual = $deployed[$name];
            if ([$table, $timing, $event] !== [$actual['EVENT_OBJECT_TABLE'], $actual['ACTION_TIMING'], $actual['EVENT_MANIPULATION']]
                || $this->sql($body) !== $this->sql($actual['ACTION_STATEMENT'])
                || str_contains($actual['SQL_MODE'], 'PAD_CHAR_TO_FULL_LENGTH')) {
                $drift[] = $name;
            }
        }
        $routine = $this->rows("SELECT SECURITY_TYPE, ROUTINE_DEFINITION, SQL_DATA_ACCESS FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='crm_sync_ack_batch_v3' AND ROUTINE_TYPE='PROCEDURE'")[0] ?? null;
        if ($routine === null) {
            $missing[] = CaptureV3Schema::ACK;
        } else {
            $parameters = $this->rows("SELECT PARAMETER_NAME, PARAMETER_MODE, DATA_TYPE, CHARACTER_SET_NAME FROM information_schema.PARAMETERS
                WHERE SPECIFIC_SCHEMA=DATABASE() AND SPECIFIC_NAME='crm_sync_ack_batch_v3' ORDER BY ORDINAL_POSITION");
            if ($routine['SECURITY_TYPE'] !== 'DEFINER' || $routine['SQL_DATA_ACCESS'] !== 'MODIFIES SQL DATA'
                || $this->sql($routine['ROUTINE_DEFINITION']) !== $this->sql($this->schema->ackBody())
                || array_map('array_values', $parameters) !== [['p_epoch', 'IN', 'longtext', 'utf8mb4'], ['p_items', 'IN', 'longtext', 'utf8mb4']]) {
                $drift[] = CaptureV3Schema::ACK;
            }
        }
        $state = isset($tables[CaptureV3Schema::STATE]) && ! in_array(CaptureV3Schema::STATE, $drift, true)
            ? ($this->rows('SELECT epoch, capture_active, manifest_sha256 FROM crm_sync_state_v3 WHERE id=1')[0] ?? null)
            : null;
        if ($state && $state['manifest_sha256'] !== $this->schema->hash) {
            $drift[] = 'manifest_sha256';
        }

        return [
            'database' => $this->database,
            'manifest_sha256' => $this->schema->hash,
            'epoch' => $state['epoch'] ?? null,
            'ready' => $missing === [] && $drift === [] && $schemaErrors === [] && (int) ($state['capture_active'] ?? 0) === 1,
            'capture_active' => (int) ($state['capture_active'] ?? 0),
            'triggers' => $presentTriggers,
            'missing' => $missing,
            'drift' => $drift,
            'schema_errors' => $schemaErrors,
        ];
    }

    public function install(?string $confirm = null): array
    {
        return $this->withLock('install', $confirm, function (): array {
            $status = $this->diagnose();
            if ($status['schema_errors']) {
                throw new RuntimeException('Deriva en CDC-16 o en el origen. Consultar diagnose.');
            }
            if ($status['drift']) {
                if (! $this->canUpgradeUsersEmailInPlace($status)) {
                    throw new RuntimeException('Deriva en CDC-16 o en el origen. Consultar diagnose.');
                }
                if (str_contains((string) $this->pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn(), 'PAD_CHAR_TO_FULL_LENGTH')) {
                    throw new RuntimeException('CDC-16 requiere SQL mode sin PAD_CHAR_TO_FULL_LENGTH.');
                }
                if (in_array('crm_cdc_v3_users_au', $status['drift'], true)) {
                    [$table, $timing, $event, $body] = $this->schema->triggers()['crm_cdc_v3_users_au'];
                    $this->pdo->exec('DROP TRIGGER `crm_cdc_v3_users_au`');
                    $this->pdo->exec("CREATE TRIGGER `crm_cdc_v3_users_au` {$timing} {$event} ON `{$table}` FOR EACH ROW {$body}");
                }
                if (in_array('manifest_sha256', $status['drift'], true)) {
                    $statement = $this->pdo->prepare('UPDATE crm_sync_state_v3 SET manifest_sha256=? WHERE id=1');
                    $statement->execute([$this->schema->hash]);
                }
                $after = $this->diagnose();
                if ($after['schema_errors'] || $after['drift'] || $after['missing'] || ! $after['ready']) {
                    throw new RuntimeException('Instalación CDC-16 incompleta. Mantener la pausa y consultar diagnose.');
                }

                return $after;
            }
            if ($status['ready']) {
                return $status;
            }
            if (str_contains((string) $this->pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn(), 'PAD_CHAR_TO_FULL_LENGTH')) {
                throw new RuntimeException('CDC-16 requiere SQL mode sin PAD_CHAR_TO_FULL_LENGTH.');
            }
            foreach (CaptureV3Schema::TABLES as $name => $sql) {
                if (in_array($name, $status['missing'], true)) {
                    $this->pdo->exec($sql);
                }
            }
            $statement = $this->pdo->prepare('INSERT INTO crm_sync_state_v3 (id, epoch, capture_active, manifest_sha256) VALUES (1, UUID(), 0, ?)
                ON DUPLICATE KEY UPDATE epoch=VALUES(epoch), capture_active=0');
            $statement->execute([$this->schema->hash]);
            foreach ($this->schema->triggers() as $name => [$table, $timing, $event, $body]) {
                if (in_array($name, $status['missing'], true)) {
                    $this->pdo->exec("CREATE TRIGGER `{$name}` {$timing} {$event} ON `{$table}` FOR EACH ROW {$body}");
                }
            }
            if (in_array(CaptureV3Schema::ACK, $status['missing'], true)) {
                $this->pdo->exec('CREATE PROCEDURE crm_sync_ack_batch_v3(
                    IN p_epoch LONGTEXT CHARACTER SET utf8mb4, IN p_items LONGTEXT CHARACTER SET utf8mb4
                ) SQL SECURITY DEFINER MODIFIES SQL DATA '.$this->schema->ackBody());
            }
            $after = $this->diagnose();
            if ($after['schema_errors'] || $after['drift'] || $after['missing']) {
                throw new RuntimeException('Instalación CDC-16 incompleta. Mantener la pausa y consultar diagnose.');
            }
            $this->pdo->exec('UPDATE crm_sync_state_v3 SET capture_active=1 WHERE id=1');

            return $this->diagnose();
        });
    }

    public function disable(?string $confirm = null): array
    {
        return $this->withLock('disable', $confirm, function (): array {
            $status = $this->diagnose();
            if ($status['epoch'] !== null) {
                $this->pdo->exec('UPDATE crm_sync_state_v3 SET capture_active=0 WHERE id=1');
            }
            foreach ($status['triggers'] as $name) {
                if (! in_array($name, $status['drift'], true)) {
                    $this->pdo->exec("DROP TRIGGER `{$name}`");
                }
            }

            return $this->diagnose();
        });
    }

    private function canUpgradeUsersEmailInPlace(array $status): bool
    {
        if ($status['missing'] !== [] || $status['capture_active'] !== 1 || $status['epoch'] === null) {
            return false;
        }
        $allowedDrift = ['crm_cdc_v3_users_au', 'manifest_sha256'];
        if (array_diff($status['drift'], $allowedDrift) !== []) {
            return false;
        }
        if (in_array('manifest_sha256', $status['drift'], true)) {
            $state = $this->rows('SELECT manifest_sha256 FROM crm_sync_state_v3 WHERE id=1')[0] ?? null;
            if (! $state || $state['manifest_sha256'] !== CaptureV3Schema::PREVIOUS_USERS_EMAIL_HASH) {
                return false;
            }
        }
        if (in_array('crm_cdc_v3_users_au', $status['drift'], true)) {
            $trigger = $this->rows("SELECT EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT, SQL_MODE
                FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='crm_cdc_v3_users_au'")[0] ?? null;
            if (! $trigger
                || [$trigger['EVENT_OBJECT_TABLE'], $trigger['ACTION_TIMING'], $trigger['EVENT_MANIPULATION']] !== ['users', 'AFTER', 'UPDATE']
                || str_contains($trigger['SQL_MODE'], 'PAD_CHAR_TO_FULL_LENGTH')
                || $this->sql($trigger['ACTION_STATEMENT']) !== $this->sql($this->schema->previousUsersUpdateTriggerBody())) {
                return false;
            }
        }

        return true;
    }

    private function validControlTable(string $name): bool
    {
        $dirty = $name === CaptureV3Schema::DIRTY;
        $fields = $dirty ? [
            'tabla' => ['varchar(64)', 'ascii_bin'],
            'tipo_clave' => ['varchar(4)', 'ascii_bin'],
            'fila_id' => ['varchar(36)', 'utf8mb4_unicode_ci'],
            'revision' => ['char(36)', 'ascii_bin'],
            'fecha_utc' => ['datetime(6)', null],
        ] : [
            'id' => ['tinyint unsigned', null],
            'epoch' => ['char(36)', 'ascii_bin'],
            'capture_active' => ['tinyint unsigned', null],
            'manifest_sha256' => ['char(64)', 'ascii_bin'],
        ];
        $expectedIndexes = $dirty ? [
            'PRIMARY' => ['tabla', 'tipo_clave', 'fila_id'],
            'crm_sync_poll_v3' => ['fecha_utc', 'tabla', 'tipo_clave', 'fila_id'],
        ] : ['PRIMARY' => ['id']];
        foreach ($this->rows('SELECT COLUMN_NAME,COLUMN_TYPE,COLLATION_NAME,IS_NULLABLE,EXTRA FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$name]) as $column) {
            $type = preg_replace('/^tinyint\(\d+\)/', 'tinyint', $column['COLUMN_TYPE']);
            if (($fields[$column['COLUMN_NAME']] ?? null) !== [$type, $column['COLLATION_NAME']]
                || $column['IS_NULLABLE'] !== 'NO' || $column['EXTRA'] !== '') {
                return false;
            }
            unset($fields[$column['COLUMN_NAME']]);
        }
        $indexes = [];
        foreach ($this->rows('SELECT INDEX_NAME,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX', [$name]) as $index) {
            if ((int) $index['NON_UNIQUE'] !== (int) ($index['INDEX_NAME'] !== 'PRIMARY') || $index['SUB_PART'] !== null) {
                return false;
            }
            $indexes[$index['INDEX_NAME']][] = $index['COLUMN_NAME'];
        }

        return $fields === [] && $indexes == $expectedIndexes;
    }

    private function withLock(string $action, ?string $confirm, callable $callback): array
    {
        if ($this->database === self::PRODUCTION_DATABASE && $confirm !== $action) {
            throw new RuntimeException("CDC-16 en producción requiere --confirm-production={$action}.");
        }
        if ($this->pdo->inTransaction() || (int) $this->pdo->query('SELECT @@autocommit')->fetchColumn() !== 1) {
            throw new RuntimeException('DDL CDC-16 requiere una sesión autocommit sin transacción.');
        }
        $lock = 'crm-cdc-v1:'.$this->database;
        if ((int) $this->rows('SELECT GET_LOCK(?, 5) AS acquired', [$lock])[0]['acquired'] !== 1) {
            throw new RuntimeException('Otro proceso administra CDC.');
        }
        try {
            return $callback();
        } finally {
            $this->rows('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function rows(string $sql, array $parameters = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function sql(?string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql ?? ''));
    }
}
