<?php

namespace App\Services\Cdc;

use LogicException;

final class CaptureV3Schema
{
    public const DIRTY = 'crm_sync_dirty_v3';

    public const STATE = 'crm_sync_state_v3';

    public const ACK = 'crm_sync_ack_batch_v3';

    public const PREVIOUS_USERS_EMAIL_HASH = '148abc84107eb0d99c14ce0ea04f1fc0d7b8c2c990e1a1734b235c40f46ded9f';

    public const TABLES = [
        self::DIRTY => <<<'SQL'
            CREATE TABLE crm_sync_dirty_v3 (
                tabla VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                tipo_clave VARCHAR(4) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                fila_id VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                revision CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                fecha_utc DATETIME(6) NOT NULL,
                PRIMARY KEY (tabla, tipo_clave, fila_id),
                KEY crm_sync_poll_v3 (fecha_utc, tabla, tipo_clave, fila_id)
            ) ENGINE=InnoDB
            SQL,
        self::STATE => <<<'SQL'
            CREATE TABLE crm_sync_state_v3 (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                epoch CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                capture_active TINYINT UNSIGNED NOT NULL,
                manifest_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
            ) ENGINE=InnoDB
            SQL,
    ];

    public readonly array $manifest;

    public readonly string $hash;

    public function __construct()
    {
        $json = file_get_contents(resource_path('sql/cdc/manifest-v3.json'));
        $this->manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->hash = hash('sha256', $json);
    }

    public function triggers(): array
    {
        $triggers = [];
        foreach ($this->manifest['tables'] as $table => $definition) {
            $kind = $definition['key']['kind'];
            $new = $this->mark($table, $kind, 'NEW.id');
            $old = $this->mark($table, $kind, 'OLD.id');
            $changed = implode(' OR ', array_map(
                fn ($column) => "NOT (BINARY OLD.`{$column}` <=> BINARY NEW.`{$column}`)",
                array_keys($definition['columns']),
            ));
            $children = $this->indirectDeletes($table);
            $triggers["crm_cdc_v3_{$table}_ai"] = [$table, 'AFTER', 'INSERT', $new];
            $triggers["crm_cdc_v3_{$table}_au"] = [$table, 'AFTER', 'UPDATE', "BEGIN
                IF NOT (BINARY OLD.id <=> BINARY NEW.id) THEN {$old}; END IF;
                IF {$changed} THEN {$new}; END IF;
            END"];
            $triggers["crm_cdc_v3_{$table}_bd"] = [$table, 'BEFORE', 'DELETE', "BEGIN
                {$children}{$old};
            END"];
        }

        return $triggers;
    }

    public function previousUsersUpdateTriggerBody(): string
    {
        $definition = $this->manifest['tables']['users'];
        $kind = $definition['key']['kind'];
        $new = $this->mark('users', $kind, 'NEW.id');
        $old = $this->mark('users', $kind, 'OLD.id');
        $columns = array_values(array_filter(
            array_keys($definition['columns']),
            fn (string $column): bool => $column !== 'email',
        ));
        $changed = implode(' OR ', array_map(
            fn (string $column): string => "NOT (BINARY OLD.`{$column}` <=> BINARY NEW.`{$column}`)",
            $columns,
        ));

        return "BEGIN
                IF NOT (BINARY OLD.id <=> BINARY NEW.id) THEN {$old}; END IF;
                IF {$changed} THEN {$new}; END IF;
            END";
    }

    public function ackBody(): string
    {
        $numeric = array_keys(array_filter($this->manifest['tables'], fn ($table) => $table['key']['kind'] === 'uint'));
        $list = implode(',', array_map(fn ($name) => "'{$name}'", $numeric));

        return str_replace('__UINT_TABLES__', $list, trim(file_get_contents(resource_path('sql/cdc/ack-batch-v3.sql'))));
    }

    private function indirectDeletes(string $parent, array $path = []): string
    {
        $result = '';
        foreach ($this->manifest['relationships'] as $relation) {
            if ($relation['parent'] !== $parent || $relation['on_delete'] === 'RESTRICT') {
                continue;
            }
            $child = $relation['child'];
            $edges = [...$path, $relation];
            $last = count($edges) - 1;
            if (in_array($child, array_column($path, 'child'), true)) {
                throw new LogicException('Ciclo en las relaciones CDC v3.');
            }
            $first = $edges[0];
            $source = "FROM `{$first['child']}` f0";
            for ($i = 1; $i <= $last; $i++) {
                $edge = $edges[$i];
                $previous = $i - 1;
                $source .= " JOIN `{$edge['child']}` f{$i} ON f{$i}.`{$edge['column']}` = f{$previous}.`{$edge['parent_column']}`";
            }
            $source .= " WHERE f0.`{$first['column']}` = OLD.`{$first['parent_column']}` ORDER BY f{$last}.id FOR UPDATE";
            $result .= $this->mark($child, $this->manifest['tables'][$child]['key']['kind'], "f{$last}.id", $source).";\n";
            if ($relation['on_delete'] === 'CASCADE') {
                $result .= $this->indirectDeletes($child, $edges);
            }
        }

        return $result;
    }

    private function mark(string $table, string $kind, string $id, string $source = ''): string
    {
        return "INSERT INTO crm_sync_dirty_v3 (tabla, tipo_clave, fila_id, revision, fecha_utc)
            SELECT '{$table}', '{$kind}', CAST({$id} AS CHAR CHARACTER SET utf8mb4), UUID(), UTC_TIMESTAMP(6) {$source}
            ON DUPLICATE KEY UPDATE fila_id = VALUES(fila_id), revision = VALUES(revision), fecha_utc = VALUES(fecha_utc)";
    }
}
