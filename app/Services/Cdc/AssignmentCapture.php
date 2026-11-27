<?php

namespace App\Services\Cdc;

use PDO;
use RuntimeException;

final class AssignmentCapture
{
    private const PRODUCTION_DATABASE = 'u480021566_kpinvest_bd';

    private const STAGING_DATABASE = 'u480021566_prueba';

    private const TEST_DATABASE = 'kp_crm_cdc_testing';

    private readonly string $database;

    public function __construct(private readonly PDO $pdo, string $expectedDatabase, string $environment)
    {
        $test = $expectedDatabase === self::TEST_DATABASE && in_array($environment, ['local', 'testing'], true);
        if (! $test && ! in_array($expectedDatabase, [self::STAGING_DATABASE, self::PRODUCTION_DATABASE], true)) {
            throw new RuntimeException('Base no autorizada para CDC. Se admiten las bases exactas de producción, pruebas y la base local aislada.');
        }

        $actualDatabase = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($actualDatabase !== $expectedDatabase) {
            throw new RuntimeException('La base de la conexión no coincide con la base solicitada.');
        }
        if (! str_contains((string) $pdo->query('SELECT VERSION()')->fetchColumn(), 'MariaDB')) {
            throw new RuntimeException('El piloto requiere MariaDB como origen.');
        }
        $this->database = $actualDatabase;
    }

    public function status(): array
    {
        $tables = $this->engines();
        $missing = array_diff(array_keys(AssignmentCaptureSchema::TABLES), array_keys($tables));
        $drift = [];
        $schemaError = null;
        try {
            $this->checkBusinessSchema();
        } catch (RuntimeException $exception) {
            $schemaError = $exception->getMessage();
        }
        $found = $this->rows('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT
            FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()');
        $byName = array_column($found, null, 'TRIGGER_NAME');
        $installed = [];
        foreach (AssignmentCaptureSchema::triggers() as $name => [$table, $timing, $event, $body]) {
            if (! isset($byName[$name])) {
                $missing[] = $name;

                continue;
            }
            $installed[] = $name;
            $row = $byName[$name];
            if ([$table, $timing, $event] !== [$row['EVENT_OBJECT_TABLE'], $row['ACTION_TIMING'], $row['EVENT_MANIPULATION']]
                || $this->normalize($body) !== $this->normalize($row['ACTION_STATEMENT'])) {
                $drift[] = $name;
            }
        }

        $routine = $this->rows("SELECT SECURITY_TYPE, ROUTINE_DEFINITION FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE' AND ROUTINE_NAME = ?", [AssignmentCaptureSchema::ACK])[0] ?? null;
        if ($routine === null) {
            $missing[] = AssignmentCaptureSchema::ACK;
        } elseif ($routine['SECURITY_TYPE'] !== 'DEFINER' || $this->normalize($routine['ROUTINE_DEFINITION']) !== $this->normalize(AssignmentCaptureSchema::ACK_BODY)) {
            $drift[] = AssignmentCaptureSchema::ACK;
        }

        $state = isset($tables['crm_sync_state'])
            ? ($this->rows('SELECT epoch, capture_active FROM crm_sync_state WHERE id = 1')[0] ?? null)
            : null;
        $ready = $schemaError === null && $missing === [] && $drift === [] && (int) ($state['capture_active'] ?? 0) === 1;

        return [
            'database' => $this->database,
            'ready' => $ready,
            'epoch' => $state['epoch'] ?? null,
            'installed_triggers' => $installed,
            'missing' => array_values($missing),
            'drift' => $drift,
            'schema_error' => $schemaError,
        ];
    }

    public function install(?string $productionConfirmation = null): array
    {
        return $this->withDdlLock('install', $productionConfirmation, function (): array {
            $status = $this->status();
            if ($status['schema_error'] !== null) {
                throw new RuntimeException($status['schema_error']);
            }
            if ($status['ready']) {
                return $status;
            }

            foreach (AssignmentCaptureSchema::TABLES as $sql) {
                $this->pdo->exec($sql);
            }
            $this->pdo->exec('INSERT INTO crm_sync_state (id, epoch, capture_active) VALUES (1, UUID(), 0)
                ON DUPLICATE KEY UPDATE epoch = VALUES(epoch), capture_active = 0');
            if ($status['drift'] !== []) {
                throw new RuntimeException('Hay objetos CDC con definiciones distintas. Revisar status antes de reemplazarlos.');
            }

            foreach (AssignmentCaptureSchema::triggers() as $name => [$table, $timing, $event, $body]) {
                if (in_array($name, $status['missing'], true)) {
                    $this->pdo->exec("CREATE TRIGGER `{$name}` {$timing} {$event} ON `{$table}` FOR EACH ROW {$body}");
                }
            }
            if (in_array(AssignmentCaptureSchema::ACK, $status['missing'], true)) {
                $this->pdo->exec(AssignmentCaptureSchema::createAckSql());
            }

            $after = $this->status();
            if ($after['schema_error'] !== null || $after['missing'] !== [] || $after['drift'] !== []) {
                throw new RuntimeException('Instalación CDC parcial. Ejecutar status y reparar con las escrituras pausadas.');
            }
            $this->pdo->exec('UPDATE crm_sync_state SET capture_active = 1 WHERE id = 1');

            return $this->status();
        });
    }

    public function disable(?string $productionConfirmation = null): array
    {
        return $this->withDdlLock('disable', $productionConfirmation, function (): array {
            $status = $this->status();
            if ($status['epoch'] !== null) {
                $this->pdo->exec('UPDATE crm_sync_state SET capture_active = 0 WHERE id = 1');
            }
            if ($status['drift'] !== []) {
                throw new RuntimeException('Hay objetos CDC distintos a los esperados. Revisar antes de retirarlos.');
            }
            foreach ($status['installed_triggers'] as $name) {
                $this->pdo->exec("DROP TRIGGER `{$name}`");
            }

            return $this->status();
        });
    }

    private function checkBusinessSchema(): void
    {
        $engines = $this->engines();
        foreach ([...array_keys(AssignmentCaptureSchema::PROJECTIONS), ...array_keys(AssignmentCaptureSchema::TABLES)] as $table) {
            if (isset($engines[$table]) && $engines[$table] !== 'InnoDB') {
                throw new RuntimeException("La tabla {$table} debe usar InnoDB.");
            }
        }
        foreach (AssignmentCaptureSchema::PROJECTIONS as $table => $expectedColumns) {
            $columns = $this->rows('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
            $primary = $this->rows("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX", [$table]);
            if (array_diff($expectedColumns, array_column($columns, 'COLUMN_NAME')) || array_column($primary, 'COLUMN_NAME') !== ['id']) {
                throw new RuntimeException("Esquema incompatible en {$table}. Revisar columnas y PK id.");
            }
        }
        $cdcIndexes = [
            'crm_sync_dirty' => [
                'PRIMARY' => ['tabla', 'fila_id'],
                'crm_sync_revision' => ['revision'],
                'crm_sync_poll' => ['fecha_utc', 'tabla', 'fila_id'],
            ],
            'crm_sync_state' => ['PRIMARY' => ['id']],
        ];
        foreach ($cdcIndexes as $table => $expectedIndexes) {
            if (! isset($engines[$table])) {
                continue;
            }
            $indexes = $this->rows('SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY SEQ_IN_INDEX', [$table]);
            foreach ($expectedIndexes as $name => $columns) {
                $matched = array_filter($indexes, fn ($index) => $index['INDEX_NAME'] === $name
                    && (int) $index['NON_UNIQUE'] === (int) ($name === 'crm_sync_poll'));
                if (array_column($matched, 'COLUMN_NAME') !== $columns) {
                    throw new RuntimeException("Índice CDC incompatible en {$table}: {$name}.");
                }
            }
        }

        $foreignKeys = $this->rows("SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_SCHEMA,
                k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r USING (CONSTRAINT_SCHEMA, TABLE_NAME, CONSTRAINT_NAME)
            WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME IN ('asignar_clientes', 'clientes_cuentas', 'users')");
        $expected = [];
        foreach (AssignmentCaptureSchema::PARENTS as $parent => $columns) {
            foreach ($columns as $column) {
                $expected[$column] = $parent;
            }
        }
        foreach ($foreignKeys as $key) {
            if (! in_array($key['UPDATE_RULE'], ['NO ACTION', 'RESTRICT'], true)) {
                throw new RuntimeException('ON UPDATE referencial no cubierto: '.$key['CONSTRAINT_NAME']);
            }
            $column = $key['COLUMN_NAME'];
            if ($key['TABLE_NAME'] === 'asignar_clientes'
                && ($expected[$column] ?? null) === $key['REFERENCED_TABLE_NAME']
                && $key['REFERENCED_TABLE_SCHEMA'] === $this->database
                && $key['REFERENCED_COLUMN_NAME'] === 'id'
                && $key['DELETE_RULE'] === 'SET NULL') {
                unset($expected[$column]);

                continue;
            }
            if (in_array($key['DELETE_RULE'], ['NO ACTION', 'RESTRICT'], true)) {
                continue;
            }
            if ($key['TABLE_NAME'] === 'users' && $column === 'supervisor_id'
                && $key['DELETE_RULE'] === 'SET NULL') {
                // supervisor_id is outside the pilot projection.
                continue;
            }
            throw new RuntimeException('ON DELETE referencial no cubierto: '.$key['CONSTRAINT_NAME']);
        }
        if ($expected !== []) {
            throw new RuntimeException('Faltan claves ON DELETE SET NULL del piloto: '.implode(', ', array_keys($expected)));
        }
    }

    private function withDdlLock(string $action, ?string $productionConfirmation, callable $callback): array
    {
        if ($this->database === self::PRODUCTION_DATABASE && $productionConfirmation !== $action) {
            throw new RuntimeException("El DDL en producción requiere --confirm-production={$action}.");
        }
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('La administración CDC usa DDL y requiere una sesión sin transacción.');
        }
        $name = 'crm-cdc-v1:'.$this->database;
        if ((int) $this->rows('SELECT GET_LOCK(?, 5) AS acquired', [$name])[0]['acquired'] !== 1) {
            throw new RuntimeException('Otra sesión administra la captura CDC.');
        }

        try {
            return $callback();
        } finally {
            $this->rows('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    private function engines(): array
    {
        return array_column($this->rows('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\''), 'ENGINE', 'TABLE_NAME');
    }

    private function rows(string $sql, array $parameters = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function normalize(?string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql ?? ''));
    }
}
