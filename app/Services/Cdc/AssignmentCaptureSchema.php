<?php

namespace App\Services\Cdc;

final class AssignmentCaptureSchema
{
    public const PROJECTIONS = [
        'asignar_clientes' => [
            'id', 'numdoc', 'operacion', 'cliente_cuenta_id', 'name', 'solicitante_user_id',
            'asesor_destino_user_id', 'fecha_solicitud', 'motivo', 'estado', 'aprobado_por_user_id',
            'fecha_aprobacion', 'observacion_resolucion', 'origen', 'created_at', 'updated_at',
        ],
        'clientes_cuentas' => ['id', 'numdoc', 'cuenta', 'nombre', 'operacion', 'entidad', 'producto', 'cosecha'],
        'users' => ['id', 'name', 'role', 'active'],
    ];

    public const PARENTS = [
        'clientes_cuentas' => ['cliente_cuenta_id'],
        'users' => ['solicitante_user_id', 'asesor_destino_user_id', 'aprobado_por_user_id'],
    ];

    public const ACK = 'crm_sync_ack_v1';

    public const TABLES = [
        'crm_sync_dirty' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS crm_sync_dirty (
                tabla VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                fila_id BIGINT UNSIGNED NOT NULL,
                revision CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                fecha_utc DATETIME(6) NOT NULL,
                PRIMARY KEY (tabla, fila_id),
                UNIQUE KEY crm_sync_revision (revision),
                KEY crm_sync_poll (fecha_utc, tabla, fila_id)
            ) ENGINE=InnoDB
            SQL,
        'crm_sync_state' => <<<'SQL'
            CREATE TABLE IF NOT EXISTS crm_sync_state (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                epoch CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                capture_active TINYINT UNSIGNED NOT NULL
            ) ENGINE=InnoDB
            SQL,
    ];

    public const ACK_BODY = <<<'SQL'
        BEGIN
            DELETE d FROM crm_sync_dirty d JOIN crm_sync_state s ON s.id = 1
            WHERE s.capture_active = 1 AND s.epoch = p_epoch
              AND d.tabla = p_tabla AND d.fila_id = p_fila_id AND d.revision = p_revision;
            SELECT ROW_COUNT() AS confirmed;
        END
        SQL;

    public static function createAckSql(): string
    {
        return 'CREATE PROCEDURE '.self::ACK.'(
            IN p_epoch CHAR(36) CHARACTER SET ascii COLLATE ascii_bin,
            IN p_tabla VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin,
            IN p_fila_id BIGINT UNSIGNED,
            IN p_revision CHAR(36) CHARACTER SET ascii COLLATE ascii_bin
        ) MODIFIES SQL DATA SQL SECURITY DEFINER '.self::ACK_BODY;
    }

    public static function triggers(): array
    {
        $triggers = [];
        foreach (self::PROJECTIONS as $table => $columns) {
            $markInsert = self::mark($table, 'NEW.id');
            $markDelete = self::mark($table, 'OLD.id');
            $markChildren = '';

            foreach (self::PARENTS[$table] ?? [] as $foreignKey) {
                // FK SET NULL does not invoke the assignment UPDATE trigger.
                $markChildren .= self::mark('asignar_clientes', 'id',
                    "FROM asignar_clientes WHERE `{$foreignKey}` = OLD.id ORDER BY id FOR UPDATE").";\n";
            }

            // Compare the replicated projection. BINARY preserves case-only text changes.
            $comparisons = array_map(
                fn ($column) => "NOT (BINARY OLD.`{$column}` <=> BINARY NEW.`{$column}`)",
                $columns,
            );
            $changed = implode(' OR ', $comparisons);
            $triggers["crm_cdc_v1_{$table}_ai"] = [$table, 'AFTER', 'INSERT', $markInsert];
            $triggers["crm_cdc_v1_{$table}_au"] = [$table, 'AFTER', 'UPDATE', "BEGIN
                IF OLD.id <> NEW.id THEN {$markDelete}; END IF;
                IF {$changed} THEN {$markInsert}; END IF;
            END"];
            $triggers["crm_cdc_v1_{$table}_bd"] = [$table, 'BEFORE', 'DELETE', "BEGIN
                {$markChildren}{$markDelete};
            END"];
        }

        return $triggers;
    }

    private static function mark(string $table, string $id, string $source = ''): string
    {
        return "INSERT INTO crm_sync_dirty (tabla, fila_id, revision, fecha_utc)
            SELECT '{$table}', {$id}, UUID(), UTC_TIMESTAMP(6) {$source}
            ON DUPLICATE KEY UPDATE revision = VALUES(revision), fecha_utc = VALUES(fecha_utc)";
    }
}
