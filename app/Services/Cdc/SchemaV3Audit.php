<?php

namespace App\Services\Cdc;

use PDO;

final class SchemaV3Audit
{
    public function __construct(private readonly PDO $pdo, private readonly CaptureV3Schema $schema) {}

    public function differences(bool $replica = false): array
    {
        $tables = $this->schema->manifest['tables'];
        $names = implode(',', array_map(fn ($table) => "'{$table}'", array_keys($tables)));
        $query = fn ($sql) => $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $engines = array_column($query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({$names})"), 'ENGINE', 'TABLE_NAME');
        $columns = [];
        foreach ($query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLLATION_NAME, IS_NULLABLE, EXTRA
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({$names})") as $row) {
            $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
        }
        $keys = [];
        foreach ($query("SELECT TABLE_NAME,COLUMN_NAME, SUB_PART FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({$names}) AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX") as $row) {
            $keys[$row['TABLE_NAME']][] = [$row['COLUMN_NAME'], $row['SUB_PART']];
        }
        $errors = [];
        foreach ($tables as $table => $definition) {
            if (($engines[$table] ?? null) !== 'InnoDB' || ($keys[$table] ?? []) !== [['id', null]]) {
                $errors[] = "{$table}: engine/PK";
            }
            foreach ($definition['columns'] as $name => $definitions) {
                $actual = $columns[$table][$name] ?? null;
                $expected = $definitions[$replica ? 'replica' : 'source'];
                if (! $actual || ! $this->matchesColumn($expected, $actual)) {
                    $errors[] = "{$table}.{$name}: tipo, nulabilidad, collation o columna generada";
                }
            }
            if ($replica && array_diff_key($columns[$table] ?? [], $definition['columns'])) {
                $errors[] = "{$table}: columnas fuera de la proyección en réplica";
            }
        }

        if ($replica) {
            foreach ($query("SELECT DISTINCT TABLE_NAME, INDEX_NAME FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ({$names}) AND NON_UNIQUE=0 AND INDEX_NAME <> 'PRIMARY'") as $index) {
                $errors[] = "{$index['TABLE_NAME']}: UNIQUE secundario inesperado {$index['INDEX_NAME']}";
            }
        }

        $graph = [];
        foreach ($query("SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME,
            k.REFERENCED_COLUMN_NAME, k.REFERENCED_TABLE_SCHEMA=DATABASE() AS same_schema, r.DELETE_RULE, r.UPDATE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
            USING (CONSTRAINT_SCHEMA,TABLE_NAME,CONSTRAINT_NAME)
            WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME IN ({$names})") as $row) {
            $normalize = fn ($rule) => $rule === 'NO ACTION' ? 'RESTRICT' : $rule;
            $graph[] = implode('|', [$row['CONSTRAINT_NAME'], $row['TABLE_NAME'], $row['COLUMN_NAME'],
                $row['REFERENCED_TABLE_NAME'], $row['REFERENCED_COLUMN_NAME'],
                $normalize($row['DELETE_RULE']), $normalize($row['UPDATE_RULE']), (int) $row['same_schema']]);
        }
        $expected = $replica ? [] : array_map(fn ($fk) => implode('|', [...array_values($fk), 1]), $this->schema->manifest['relationships']);
        sort($graph);
        sort($expected);
        if ($graph !== $expected) {
            foreach (array_diff($expected, $graph) as $edge) {
                $errors[] = 'FK esperada: '.$edge;
            }
            foreach (array_diff($graph, $expected) as $edge) {
                $errors[] = 'FK inesperada: '.$edge;
            }
        }

        return $errors;
    }

    private function matchesColumn(string $definition, array $actual): bool
    {
        preg_match('/^(enum\([^)]*\)|[a-z]+(?:\([0-9,]+\))?)(\s+UNSIGNED)?/i', $definition, $type);
        $expectedType = $type[1].(isset($type[2]) ? ' unsigned' : '');
        $normalize = fn ($value) => preg_replace('/^(bigint|int|smallint|tinyint)\(\d+\)( unsigned)?$/', '$1$2', $value);
        preg_match('/\bCOLLATE\s+(\w+)/i', $definition, $collation);
        $expectedCollation = $collation[1] ?? (preg_match('/^(var)?char|^(long)?text|^enum/', $expectedType) ? 'utf8mb4_unicode_ci' : null);

        return $normalize($expectedType) === $normalize($actual['COLUMN_TYPE'])
            && $expectedCollation === $actual['COLLATION_NAME']
            && $actual['IS_NULLABLE'] === (str_contains($definition, 'NOT NULL') ? 'NO' : 'YES')
            && ! preg_match('/\b(?:VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', $actual['EXTRA']);
    }
}
