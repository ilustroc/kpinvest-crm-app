<?php

namespace Tests\Feature;

use App\Services\Cdc\AssignmentCaptureSchema;
use App\Services\Cdc\CaptureV3;
use App\Services\Cdc\CaptureV3Schema;
use App\Services\Cdc\SchemaV3Audit;
use PDO;
use PDOException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class CaptureV3Test extends TestCase
{
    private PDO $db;

    private CaptureV3Schema $schema;

    private CaptureV3 $admin;

    private const TEXT_ID = 'Avisó-😀';

    protected function setUp(): void
    {
        parent::setUp();
        if (! getenv('CRM_CDC16_SOURCE_HOST')) {
            $this->markTestSkipped('Configurar la instancia sintética de CDC-16.');
        }
        $this->db = $this->connect();
        $this->schema = new CaptureV3Schema;
        $this->admin = new CaptureV3($this->db, CaptureV3::TEST_DATABASE, 'testing', $this->schema);
        $this->installLegacyFixture();
        $this->admin->install();
    }

    public function test_manifest_and_every_table_capture_insert_update_and_delete_row(): void
    {
        $manifest = $this->schema->manifest;
        $this->assertCount(16, $manifest['tables']);
        $this->assertSame(195, array_sum(array_map(fn ($table) => count($table['columns']), $manifest['tables'])));
        $this->assertSame('65002982193c44f0fc71c4547354400ff9054e399ab416d80d76c32b6448223c', $this->schema->hash);
        $this->assertCount(16, $manifest['relationships']);
        $diagnosed = $this->admin->diagnose();
        $this->assertSame('65002982193c44f0fc71c4547354400ff9054e399ab416d80d76c32b6448223c', $diagnosed['manifest_sha256']);
        $this->assertCount(48, $diagnosed['triggers']);
        $this->assertSame('preexisting-fixture', $this->businessValue('migrations', '40000', 'migration'));
        $this->assertNull($this->item('migrations', '40000'));
        foreach ($manifest['excluded_columns'] as $table => $columns) {
            $this->assertSame([], array_intersect($columns, array_keys($manifest['tables'][$table]['columns'])));
        }
        $this->assertSame([], array_intersect($manifest['excluded_tables'], array_keys($manifest['tables'])));
        $updates = [
            'migrations' => "migration='Fixture'",
            'users' => "name='PERSONA SINTÉTICA', updated_at=updated_at",
            'clientes_cuentas' => 'deuda_total=123.45, updated_at=updated_at',
            'ccd_archivos' => "path='fixture/new.pdf', updated_at=updated_at",
            'pagos_lotes' => 'total_registros=4, updated_at=updated_at',
            'ccd_association_runs' => 'processed=4, updated_at=updated_at',
            'asignar_clientes' => "estado='rechazada', updated_at=updated_at",
            'cliente_bloqueos' => "motivo='fixture', updated_at=updated_at",
            'cna_solicitudes' => "nota='fixture', updated_at=updated_at",
            'ccd_clientes' => "pdf='new.pdf'",
            'pagos' => 'monto_pagado=12.50, updated_at=updated_at',
            'promesas_pago' => 'monto=12.50, updated_at=updated_at',
            'notifications' => "type='Fixture', updated_at=updated_at",
            'ccd_cliente_cuenta' => "estado='confirmada', updated_at=updated_at",
            'promesa_cuotas' => 'monto=12.50, updated_at=updated_at',
            'promesa_operaciones' => "operacion='000008', updated_at=updated_at",
        ];
        $this->db->beginTransaction();
        try {
            $this->seedGraph();
            foreach ($updates as $table => $update) {
                $id = $table === 'notifications' ? self::TEXT_ID : '101';
                $before = $this->item($table, $id);
                $this->assertNotNull($before, $table);
                $hasTimestamp = isset($manifest['tables'][$table]['columns']['updated_at']);
                $timestamp = $hasTimestamp ? $this->businessValue($table, $id, 'updated_at') : null;
                $this->db->prepare("UPDATE `{$table}` SET {$update} WHERE id=?")->execute([$id]);
                $this->assertNotSame($before, $this->item($table, $id), $table);
                if ($hasTimestamp) {
                    $this->assertSame($timestamp, $this->businessValue($table, $id, 'updated_at'), $table);
                }
            }
            foreach (array_reverse(array_keys($updates)) as $table) {
                $id = $table === 'notifications' ? self::TEXT_ID : '101';
                $before = $this->item($table, $id);
                $this->deleteRow($table, $id);
                $this->assertNotSame($before, $this->item($table, $id), $table);
                $this->assertFalse($this->businessValue($table, $id, 'id'), $table);
            }
        } finally {
            $this->db->rollBack();
        }
        foreach ($updates as $table => $_) {
            $this->assertNull($this->item($table, $table === 'notifications' ? self::TEXT_ID : '101'), $table);
        }
    }

    public function test_all_fk_actions_and_restrict_statement_rollback(): void
    {
        $this->db->beginTransaction();
        try {
            $this->seedGraph();
            foreach (['ccd_archivos', 'ccd_clientes', 'clientes_cuentas'] as $table) {
                $before = $this->item($table);
                $assignment = $this->item('asignar_clientes');
                $this->reject(fn () => $this->deleteRow($table), 1451);
                $this->assertSame($before, $this->item($table));
                $this->assertSame($assignment, $this->item('asignar_clientes'));
                $this->assertSame('101', $this->businessValue($table, '101', 'id'));
            }
            $this->reject(fn () => $this->db->exec('UPDATE promesas_pago SET id=102 WHERE id=101'), 1451);
            $this->deleteRow('ccd_cliente_cuenta');
            $this->db->exec('INSERT INTO ccd_cliente_cuenta (id,ccd_cliente_id,cliente_cuenta_id,confirmado_por_user_id) VALUES (101,101,101,101)');
            foreach (['users', 'pagos_lotes', 'promesas_pago', 'clientes_cuentas'] as $parent) {
                if ($parent === 'clientes_cuentas') {
                    $this->deleteRow('ccd_cliente_cuenta');
                }
                $related = array_filter($this->schema->manifest['relationships'], fn ($fk) => $fk['parent'] === $parent && $fk['on_delete'] !== 'RESTRICT');
                $before = [];
                foreach ($related as $fk) {
                    $before[$fk['child']] = $this->item($fk['child']);
                }
                $this->deleteRow($parent);
                foreach ($related as $fk) {
                    $this->assertNotSame($before[$fk['child']], $this->item($fk['child']), $fk['name']);
                    $this->assertSame($fk['on_delete'] === 'CASCADE' ? false : null,
                        $this->businessValue($fk['child'], '101', $fk['column']), $fk['name']);
                }
            }
        } finally {
            $this->db->rollBack();
        }
    }

    public function test_text_aliases_and_numeric_pk_moves_preserve_exact_identities(): void
    {
        $this->db->beginTransaction();
        try {
            $this->seedGraph();
            $old = $this->item('notifications', self::TEXT_ID);
            $this->db->exec("UPDATE notifications SET id='AVISO-😀' WHERE id='Avisó-😀'");
            $new = $this->item('notifications', self::TEXT_ID);
            $this->assertSame('AVISO-😀', $new['fila_id']);
            $this->assertNotSame($old['revision'], $new['revision']);
            $this->assertSame('1', $this->db->query("SELECT COUNT(*) FROM crm_sync_dirty_v3 WHERE tabla='notifications' AND fila_id='Avisó-😀'")->fetchColumn());
            $this->db->exec("UPDATE notifications SET id='Otra-😀' WHERE id='AVISO-😀'");
            $this->assertNotNull($this->item('notifications', 'AVISO-😀'));
            $this->assertNotNull($this->item('notifications', 'Otra-😀'));
            $this->assertFalse($this->businessValue('notifications', 'AVISO-😀', 'id'));
            $this->db->exec('UPDATE ccd_association_runs SET id=18446744073709551615 WHERE id=101');
            $this->assertNotNull($this->item('ccd_association_runs', '101'));
            $this->assertNotNull($this->item('ccd_association_runs', '18446744073709551615'));
            $this->assertFalse($this->businessValue('ccd_association_runs', '101', 'id'));
        } finally {
            $this->db->rollBack();
        }
    }

    public function test_excluded_changes_do_not_mark_but_authorized_email_and_timestamp_do(): void
    {
        $this->db->beginTransaction();
        try {
            $this->seedGraph();
            $user = $this->item('users');
            $notice = $this->item('notifications', self::TEXT_ID);
            $this->db->exec("UPDATE users SET password='changed', remember_token=NULL, email_verified_at=UTC_TIMESTAMP(), updated_at=updated_at WHERE id=101");
            $this->db->exec("UPDATE notifications SET data='private-changed', updated_at=updated_at WHERE id='Avisó-😀'");
            $this->assertSame($user, $this->item('users'));
            $this->assertSame($notice, $this->item('notifications', self::TEXT_ID));
            $this->db->exec("UPDATE users SET email='different@example.test', updated_at=updated_at WHERE id=101");
            $afterEmail = $this->item('users');
            $this->assertNotSame($user, $afterEmail);
            $this->db->exec("UPDATE users SET password='changed-again', updated_at='2026-01-02 12:00:00' WHERE id=101");
            $this->assertNotSame($afterEmail, $this->item('users'));
        } finally {
            $this->db->rollBack();
        }
    }

    public function test_ack_exact_alias_epoch_limit_and_lost_response(): void
    {
        $key = 'Alért-😀';
        $this->db->exec("INSERT INTO notifications (id,type,notifiable_type,notifiable_id,data) VALUES ('{$key}','fixture','fixture',1,'synthetic')");
        $old = $this->item('notifications', $key);
        $this->db->exec("UPDATE notifications SET id='ALERT-😀' WHERE id='{$key}'");
        $latest = $this->item('notifications', $key);
        $batch = $this->ack([$old, $this->itemFrom('migrations', '4294967295', $latest['revision'])]);
        $this->assertSame(['superseded', 'already_absent'], array_column($batch, 'status'));
        $this->assertSame('ALERT-😀', $batch[0]['current_fila_id']);
        $this->assertSame($latest['revision'], $batch[0]['current_revision']);
        $staleAlias = $latest;
        $staleAlias['fila_id'] = $key;
        $this->assertSame('superseded', $this->ack([$staleAlias])[0]['status']);
        $this->assertSame('pending_epoch_check', $this->ack([$latest], '00000000-0000-0000-0000-000000000000')[0]['status']);
        $this->assertSame($latest, $this->item('notifications', $key));
        foreach ([
            [], array_fill(0, 501, $latest), [$latest, $latest], [$latest, $staleAlias],
            [$latest, $this->itemFrom('users', '18446744073709551616', $latest['revision'])],
            [$latest, $this->itemFrom('migrations', '4294967296', $latest['revision'])],
            [$latest, $this->itemFrom('users', '0001', $latest['revision'])],
            [$latest, $this->itemFrom('personal_access_tokens', '1', $latest['revision'])],
            [array_replace($latest, ['fila_id' => 100])], [array_replace($latest, ['tipo_clave' => 'uint'])],
            [array_replace($latest, ['fila_id' => str_repeat('😀', 37)])],
        ] as $invalid) {
            $this->reject(fn () => $this->ack($invalid));
            $this->assertSame($latest, $this->item('notifications', $key));
        }
        $this->db->beginTransaction();
        try {
            $this->reject(fn () => $this->ack([$latest]), 1644);
            $this->assertTrue($this->db->inTransaction());
        } finally {
            $this->db->rollBack();
        }
        $result = $this->ack([$latest])[0];
        $this->assertSame('3', $result['contract_version']);
        $this->assertSame('1', $result['idx']);
        $this->assertSame('confirmed', $result['status']);
        $this->assertSame('already_absent', $this->ack([$latest])[0]['status']);
        $this->deleteRow('notifications', $key);
    }

    public function test_ack_500_and_statement_failure_rolls_back_every_delete_row(): void
    {
        $this->db->exec("INSERT INTO migrations(id,migration,batch) SELECT 10000+seq,'bulk-fixture',1 FROM seq_1_to_500");
        $items = $this->db->query("SELECT tabla,tipo_clave,fila_id,revision FROM crm_sync_dirty_v3
            WHERE tabla='migrations' AND fila_id BETWEEN '10001' AND '10500' ORDER BY fila_id")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(500, $items);
        $this->db->exec("CREATE TRIGGER fixture_ack_failure BEFORE DELETE ON crm_sync_dirty_v3 FOR EACH ROW
            BEGIN IF OLD.fila_id='10250' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'; END IF; END");
        try {
            $this->reject(fn () => $this->ack($items), 1644);
            $this->assertFalse($this->db->inTransaction());
            $this->assertSame($items[0], $this->item('migrations', $items[0]['fila_id']));
            $this->assertSame($items[499], $this->item('migrations', $items[499]['fila_id']));
        } finally {
            $this->db->exec('DROP TRIGGER fixture_ack_failure');
        }
        $started = hrtime(true);
        $result = $this->ack($items);
        $this->assertSame(array_fill(0, 500, 'confirmed'), array_column($result, 'status'));
        $this->assertSame(array_column($items, 'fila_id'), array_column($result, 'fila_id'));
        fwrite(STDOUT, sprintf("\nCDC-16 ACK 500 local: %.2f ms\n", (hrtime(true) - $started) / 1e6));
        $this->db->exec('DELETE FROM migrations WHERE id BETWEEN 10001 AND 10500');
    }

    public function test_concurrent_ack_reads_current_revision_after_writer_commits(): void
    {
        $this->db->exec("INSERT INTO migrations (id,migration,batch) VALUES (801,'race-fixture',1)");
        $old = $this->item('migrations', '801');
        $epoch = $this->epoch();
        $worker = $this->workerCode().<<<'PHP'
            $statement = $db->prepare('CALL crm_sync_ack_batch_v3(?,?)');
            $statement->execute([$argv[1], $argv[2]]);
            echo json_encode($statement->fetch(PDO::FETCH_ASSOC));
            PHP;
        $process = new Process([PHP_BINARY, '-r', $worker, $epoch, json_encode([$old], JSON_THROW_ON_ERROR)], timeout: 10);
        $this->db->beginTransaction();
        try {
            $this->db->exec('UPDATE migrations SET batch=2 WHERE id=801');
            $current = $this->item('migrations', '801');
            $process->start();
            $this->waitForQuery($process, 'CALL crm_sync_ack_batch_v3');
            $this->db->commit();
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $row = json_decode(explode("\n", $process->getOutput(), 2)[1], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('superseded', $row['status']);
            $this->assertSame($current, $this->item('migrations', '801'));
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $process->stop();
        }
        $this->assertSame('confirmed', $this->ack([$current])[0]['status']);
        $this->deleteRow('migrations', '801');
    }

    public function test_parent_delete_captures_a_concurrently_committed_child(): void
    {
        $this->db->exec("INSERT INTO pagos_lotes (id,archivo) VALUES (802,'fixture')");
        $process = new Process([PHP_BINARY, '-r', $this->workerCode().'$db->exec("DELETE FROM pagos_lotes WHERE id=802");'], timeout: 10);
        $this->db->beginTransaction();
        try {
            $this->db->exec('INSERT INTO pagos(id,lote_id,monto_pagado) VALUES (802,802,10.00)');
            $old = $this->item('pagos', '802');
            $process->start();
            $this->waitForQuery($process, 'DELETE FROM pagos_lotes');
            $this->db->commit();
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $this->assertNull($this->businessValue('pagos', '802', 'lote_id'));
            $this->assertNotSame($old, $this->item('pagos', '802'));
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $process->stop();
        }
        $this->deleteRow('pagos', '802');
    }

    public function test_partial_install_drift_repair_and_disable_preserve_legacy(): void
    {
        $before = $this->legacySnapshot();
        $epoch = $this->epoch();
        $this->db->exec('DROP TRIGGER crm_cdc_v3_notifications_ai');
        $this->assertContains('crm_cdc_v3_notifications_ai', $this->admin->diagnose()['missing']);
        $repair = $this->admin->install();
        $this->assertTrue($repair['ready']);
        $this->assertNotSame($epoch, $repair['epoch']);
        $this->assertSame($before, $this->legacySnapshot());
        $pending = $this->db->query('SELECT * FROM crm_sync_dirty_v3 ORDER BY tabla,tipo_clave,fila_id')->fetchAll(PDO::FETCH_ASSOC);
        $this->db->exec('ALTER TABLE notifications MODIFY id CHAR(36) COLLATE utf8mb4_bin NOT NULL');
        try {
            $this->assertNotEmpty($this->admin->diagnose()['schema_errors']);
            try {
                $this->admin->install();
                $this->fail('Instalación aceptó deriva de collation.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Deriva', $exception->getMessage());
            }
        } finally {
            $this->db->exec('ALTER TABLE notifications MODIFY id CHAR(36) COLLATE utf8mb4_unicode_ci NOT NULL');
        }
        $disabled = $this->admin->disable();
        $this->assertSame([], $disabled['triggers']);
        $this->assertSame(0, $disabled['capture_active']);
        $item = $this->itemFrom('users', '9001', '00000000-0000-0000-0000-000000009001');
        $this->assertSame('pending_epoch_check', $this->ack([$item], $disabled['epoch'])[0]['status']);
        $this->assertSame($pending, $this->db->query('SELECT * FROM crm_sync_dirty_v3 ORDER BY tabla,tipo_clave,fila_id')->fetchAll(PDO::FETCH_ASSOC));
        $this->assertSame($before, $this->legacySnapshot());
        $this->assertTrue($this->admin->install()['ready']);
        $this->assertSame($before, $this->legacySnapshot());
    }

    public function test_in_place_users_email_upgrade_preserves_epoch_and_pending_revisions(): void
    {
        $epochBefore = $this->epoch();
        $this->db->exec("INSERT INTO crm_sync_dirty_v3 (tabla, tipo_clave, fila_id, revision, fecha_utc)
            VALUES ('users', 'uint', '9901', '00000000-0000-0000-0000-000000009901', UTC_TIMESTAMP(6))
            ON DUPLICATE KEY UPDATE revision=VALUES(revision), fecha_utc=VALUES(fecha_utc)");
        $pendingBefore = $this->db->query('SELECT * FROM crm_sync_dirty_v3 ORDER BY tabla,tipo_clave,fila_id')->fetchAll(PDO::FETCH_ASSOC);

        $this->db->exec('DROP TRIGGER crm_cdc_v3_users_au');
        $this->db->exec('CREATE TRIGGER `crm_cdc_v3_users_au` AFTER UPDATE ON `users` FOR EACH ROW '.$this->schema->previousUsersUpdateTriggerBody());
        $this->db->prepare('UPDATE crm_sync_state_v3 SET manifest_sha256=? WHERE id=1')
            ->execute([CaptureV3Schema::PREVIOUS_USERS_EMAIL_HASH]);

        $preUpgrade = $this->admin->diagnose();
        $this->assertFalse($preUpgrade['ready']);
        $this->assertSame([], $preUpgrade['missing']);
        $this->assertSame([], $preUpgrade['schema_errors']);
        $this->assertEqualsCanonicalizing(['crm_cdc_v3_users_au', 'manifest_sha256'], $preUpgrade['drift']);

        $upgraded = $this->admin->install();
        $this->assertTrue($upgraded['ready']);
        $this->assertSame($epochBefore, $upgraded['epoch']);
        $this->assertSame('65002982193c44f0fc71c4547354400ff9054e399ab416d80d76c32b6448223c', $upgraded['manifest_sha256']);
        $this->assertCount(48, $upgraded['triggers']);
        $this->assertSame($pendingBefore, $this->db->query('SELECT * FROM crm_sync_dirty_v3 ORDER BY tabla,tipo_clave,fila_id')->fetchAll(PDO::FETCH_ASSOC));

        $idempotent = $this->admin->install();
        $this->assertTrue($idempotent['ready']);
        $this->assertSame($epochBefore, $idempotent['epoch']);

        $this->db->beginTransaction();
        try {
            $this->seedGraph();
            $beforeEmail = $this->item('users');
            $this->db->exec("UPDATE users SET email='upgraded@example.test', updated_at=updated_at WHERE id=101");
            $this->assertNotSame($beforeEmail, $this->item('users'));
        } finally {
            $this->db->rollBack();
        }

        $this->db->prepare('UPDATE crm_sync_state_v3 SET manifest_sha256=? WHERE id=1')
            ->execute([str_repeat('a', 64)]);
        try {
            try {
                $this->admin->install();
                $this->fail('Instalación aceptó hash desconocido en manifest_sha256.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Deriva', $exception->getMessage());
            }
        } finally {
            $this->db->prepare('UPDATE crm_sync_state_v3 SET manifest_sha256=? WHERE id=1')
                ->execute([$this->schema->hash]);
            $this->db->exec("DELETE FROM crm_sync_dirty_v3 WHERE tabla='users' AND fila_id='9901'");
        }
    }

    public function test_source_and_mysql_replica_round_trip_the_195_column_manifest(): void
    {
        if (! getenv('CRM_CDC16_REPLICA_HOST')) {
            $this->markTestSkipped('Configurar réplica MySQL sintética.');
        }
        $target = $this->connect(true);
        $this->assertSame([], (new SchemaV3Audit($target, $this->schema))->differences(replica: true));
        $this->db->beginTransaction();
        $target->beginTransaction();
        try {
            $this->seedGraph();
            foreach ($this->schema->manifest['tables'] as $table => $definition) {
                $columns = implode(',', array_map(fn ($name) => "`{$name}`", array_keys($definition['columns'])));
                $values = implode(',', array_fill(0, count($definition['columns']), '?'));
                $id = $table === 'notifications' ? self::TEXT_ID : '101';
                $sql = "SELECT {$columns} FROM `{$table}` WHERE id=?";
                $read = $this->db->prepare($sql);
                $read->execute([$id]);
                $row = $read->fetch(PDO::FETCH_ASSOC);
                $target->prepare("INSERT INTO `{$table}` ({$columns}) VALUES ({$values})")->execute(array_values($row));
                $written = $target->prepare($sql);
                $written->execute([$id]);
                $this->assertSame($row, $written->fetch(PDO::FETCH_ASSOC), $table);
            }
        } finally {
            $target->rollBack();
            $this->db->rollBack();
        }
    }

    public function test_snapshot_holds_insert_update_delete_and_pk_move_until_replay(): void
    {
        $writer = $this->connect();
        $statement = "INSERT INTO migrations(id,migration,batch) VALUES (50101,'update',1),(50102,'delete',1),(50103,'move',1)";
        $writer->exec($statement);
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            $epoch = $this->epoch();
            $writer->beginTransaction();
            $writer->exec("INSERT INTO migrations(id,migration,batch) VALUES (50100,'insert',2)");
            $writer->exec('UPDATE migrations SET batch=2 WHERE id=50101');
            $writer->exec('DELETE FROM migrations WHERE id=50102');
            $writer->exec('UPDATE migrations SET id=50104 WHERE id=50103');
            $writer->commit();
            $this->assertSame(['50101', '50102', '50103'], $this->db->query(
                'SELECT id FROM migrations WHERE id BETWEEN 50100 AND 50104 ORDER BY id'
            )->fetchAll(PDO::FETCH_COLUMN));
            $this->assertSame('1', $this->businessValue('migrations', '50101', 'batch'));
            $this->assertNull($this->item('migrations', '50100'));
            $this->assertNull($this->item('migrations', '50104'));
        } finally {
            $this->db->exec('COMMIT');
        }
        $this->assertSame($epoch, $this->epoch());
        $this->assertSame(['50100', '50101', '50104'], $this->db->query(
            'SELECT id FROM migrations WHERE id BETWEEN 50100 AND 50104 ORDER BY id'
        )->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame('2', $this->businessValue('migrations', '50101', 'batch'));
        foreach (range(50100, 50104) as $id) {
            $this->assertNotNull($this->item('migrations', (string) $id));
        }
        $writer->exec('DELETE FROM migrations WHERE id BETWEEN 50100 AND 50104');
    }

    public function test_mysql_observer_with_batch_one_sees_fk_closure_only_after_commit(): void
    {
        if (! getenv('CRM_CDC16_REPLICA_HOST')) {
            $this->markTestSkipped('Configurar réplica MySQL sintética.');
        }
        $target = $this->connect(true);
        $observer = $this->connect(true);
        $reader = fn () => $observer->query('SELECT lote_id FROM pagos WHERE id=50201')->fetchColumn();
        $target->exec("INSERT INTO pagos_lotes(id,archivo,total_registros) VALUES(50201,'fixture',0)");
        $target->exec('INSERT INTO pagos(id,lote_id,monto_pagado) VALUES(50201,50201,10.01)');
        $this->db->exec("INSERT INTO pagos_lotes(id,archivo) VALUES(50201,'fixture')");
        $this->db->exec('INSERT INTO pagos(id,lote_id,monto_pagado) VALUES(50201,50201,10.01)');
        $this->deleteRow('pagos_lotes', '50201');
        try {
            $item = $this->item('pagos_lotes', '50201'); // one queued parent as the initial batch
            $child = $this->item('pagos', '50201');
            $this->assertFalse($this->businessValue('pagos_lotes', '50201', 'id'));
            $this->assertNull($this->businessValue('pagos', '50201', 'lote_id'));
            $target->beginTransaction();
            $target->exec('UPDATE pagos SET lote_id=NULL WHERE id=50201');
            $target->exec('DELETE FROM pagos_lotes WHERE id=50201');
            $this->assertSame('50201', $reader());
            $target->rollBack();
            $this->assertSame($item, $this->item('pagos_lotes', '50201'));
            $this->assertSame($child, $this->item('pagos', '50201'));
            $target->beginTransaction();
            $target->exec('UPDATE pagos SET lote_id=NULL WHERE id=50201');
            $target->exec('DELETE FROM pagos_lotes WHERE id=50201');
            $this->assertSame('50201', $reader());
            $target->commit();
            $this->assertNull($reader());
            $this->assertSame(['confirmed', 'confirmed'], array_column($this->ack([$item, $child]), 'status'));
        } finally {
            if ($target->inTransaction()) {
                $target->rollBack();
            }
            $target->exec('DELETE FROM pagos WHERE id=50201');
            $target->exec('DELETE FROM pagos_lotes WHERE id=50201');
            $this->deleteRow('pagos', '50201');
        }
    }

    public function test_read_only_consumer_uses_column_grants_and_only_ack_v3(): void
    {
        $name = uniqid('cdc16_consumer_');
        $password = bin2hex(random_bytes(16));
        $database = CaptureV3::TEST_DATABASE;
        $this->db->exec("CREATE USER '{$name}'@'%' IDENTIFIED BY '{$password}'");
        try {
            foreach ($this->schema->manifest['tables'] as $table => $definition) {
                $columns = implode(',', array_map(fn ($column) => "`{$column}`", array_keys($definition['columns'])));
                $this->db->exec("GRANT SELECT ({$columns}) ON `{$database}`.`{$table}` TO '{$name}'@'%'");
            }
            $this->db->exec("GRANT SELECT ON `{$database}`.crm_sync_dirty_v3 TO '{$name}'@'%'");
            $this->db->exec("GRANT EXECUTE ON PROCEDURE `{$database}`.crm_sync_ack_batch_v3 TO '{$name}'@'%'");
            $consumer = $this->connect(user: $name, password: $password);
            $this->assertNotFalse($consumer->query('SELECT id,name,email,role FROM users'));
            foreach ([
                'SELECT password,remember_token,email_verified_at FROM users',
                'SELECT data FROM notifications',
                'DELETE FROM crm_sync_dirty_v3',
                'SELECT revision FROM crm_sync_dirty',
            ] as $forbidden) {
                try {
                    $consumer->exec($forbidden);
                    $this->fail('El consumidor accedió fuera de la proyección.');
                } catch (PDOException $exception) {
                    $this->assertContains((int) $exception->errorInfo[1], [1142, 1143]);
                }
            }
            $statement = $consumer->prepare('CALL crm_sync_ack_batch_v3(?, ?)');
            $statement->execute([$this->epoch(), json_encode([
                $this->itemFrom('migrations', '4294967295', '00000000-0000-0000-0000-000000000000'),
            ], JSON_THROW_ON_ERROR)]);
            $this->assertSame('already_absent', $statement->fetch(PDO::FETCH_ASSOC)['status']);
            $statement->closeCursor();
        } finally {
            $this->db->exec("DROP USER '{$name}'@'%'");
        }
    }

    public function test_local_bulk_and_fk_fanout(): void
    {
        $samples = [];
        foreach ([100, 500, 1000, 10000] as $size) {
            $this->db->beginTransaction();
            try {
                $started = hrtime(true);
                $this->db->exec("INSERT INTO asignar_clientes(id,numdoc,operacion) SELECT 20000+seq,'000100',seq FROM seq_1_to_{$size}");
                $samples[] = sprintf('%d=%.2fms', $size, (hrtime(true) - $started) / 1e6);
                $this->assertSame((string) $size, $this->db->query("SELECT COUNT(*) FROM crm_sync_dirty_v3 d JOIN asignar_clientes a ON a.id=CAST(d.fila_id AS UNSIGNED) WHERE d.tabla='asignar_clientes' AND a.numdoc='000100'")->fetchColumn());
            } finally {
                $this->db->rollBack();
            }
        }
        $this->db->beginTransaction();
        try {
            $this->db->exec("INSERT INTO pagos_lotes(id,archivo) VALUES (900,'fanout')");
            $this->db->exec('INSERT INTO pagos(id,lote_id,monto_pagado) SELECT 20000+seq,900,1.25 FROM seq_1_to_1000');
            $this->db->exec("DELETE FROM crm_sync_dirty_v3 WHERE tabla='pagos' AND fila_id BETWEEN '20001' AND '21000'");
            $started = hrtime(true);
            $this->deleteRow('pagos_lotes', '900');
            $fanout = (hrtime(true) - $started) / 1e6;
            $this->assertSame('1000', $this->db->query("SELECT COUNT(*) FROM crm_sync_dirty_v3 WHERE tabla='pagos' AND fila_id BETWEEN '20001' AND '21000'")->fetchColumn());
        } finally {
            $this->db->rollBack();
        }
        $this->db->beginTransaction();
        try {
            $started = hrtime(true);
            $this->db->exec("INSERT INTO ccd_clientes(id,numdoc,pdf)
                SELECT 30000+seq,LPAD(seq,8,'0'),CONCAT('fixture-',seq,'.pdf') FROM seq_1_to_10000");
            $ccdTime = (hrtime(true) - $started) / 1e6;
            $this->assertSame('10000', $this->db->query("SELECT COUNT(*) FROM crm_sync_dirty_v3 WHERE tabla='ccd_clientes'
                AND fila_id BETWEEN '30001' AND '40000'")->fetchColumn());
        } finally {
            $this->db->rollBack();
        }
        fwrite(STDOUT, sprintf("\nCDC-16 bulk local %s; fanout=%.2fms; CCD 10000=%.2fms; PHP peak=%.1f MiB\n",
            implode(', ', $samples), $fanout, $ccdTime, memory_get_peak_usage(true) / 1048576));
    }

    private function installLegacyFixture(): void
    {
        if ($this->db->query("SHOW TABLES LIKE 'crm_sync_state'")->fetchColumn() !== false) {
            return;
        }
        $this->db->exec("INSERT INTO migrations(id,migration,batch) VALUES(40000,'preexisting-fixture',1)");
        foreach (AssignmentCaptureSchema::TABLES as $sql) {
            $this->db->exec($sql);
        }
        $this->db->exec("INSERT IGNORE INTO crm_sync_state VALUES (1,'00000000-0000-0000-0000-000000000101',1)");
        $this->db->exec("INSERT IGNORE INTO crm_sync_dirty VALUES ('users',9001,'00000000-0000-0000-0000-000000009001','2026-01-01')");
        $this->db->exec(str_replace('CREATE PROCEDURE', 'CREATE PROCEDURE IF NOT EXISTS', AssignmentCaptureSchema::createAckSql()));
        $v2 = str_replace('__DEFINER__', 'CURRENT_USER', file_get_contents(resource_path('sql/cdc/crm_sync_ack_batch_v2.sql')));
        $this->db->exec(str_replace('PROCEDURE crm_sync_ack_batch_v2', 'PROCEDURE IF NOT EXISTS crm_sync_ack_batch_v2', $v2));
        foreach (AssignmentCaptureSchema::triggers() as $name => [$table, $timing, $event, $body]) {
            $this->db->exec("CREATE TRIGGER IF NOT EXISTS `{$name}` {$timing} {$event} ON `{$table}` FOR EACH ROW {$body}");
        }
    }

    private function legacySnapshot(): array
    {
        return [
            $this->db->query('SELECT * FROM crm_sync_state')->fetchAll(PDO::FETCH_ASSOC),
            $this->db->query('SELECT * FROM crm_sync_dirty ORDER BY tabla,fila_id')->fetchAll(PDO::FETCH_ASSOC),
            $this->db->query('SHOW CREATE PROCEDURE crm_sync_ack_v1')->fetch(PDO::FETCH_NUM)[2],
            $this->db->query('SHOW CREATE PROCEDURE crm_sync_ack_batch_v2')->fetch(PDO::FETCH_NUM)[2],
            $this->db->query("SELECT TRIGGER_NAME,ACTION_STATEMENT,ACTION_ORDER FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'crm_cdc_v1_%' ORDER BY TRIGGER_NAME")->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    private function waitForQuery(Process $process, string $prefix): void
    {
        $this->assertTrue($process->waitUntil(fn ($type, $output) => $type === Process::OUT && str_contains($output, "\n")));
        $id = (int) $process->getOutput();
        $query = $this->connect()->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID=? AND COMMAND=\'Query\' AND (INFO LIKE ? OR ?=1)');
        $deadline = microtime(true) + 2;
        do {
            $query->execute([$id, $prefix.'%', (int) str_starts_with($prefix, 'CALL')]);
            // A CALL may expose its inner statement instead of CALL in PROCESSLIST.
            if ((int) $query->fetchColumn() === 1) {
                return;
            }
            usleep(10_000);
        } while ($process->isRunning() && microtime(true) < $deadline);
        $this->fail('No se observó la sesión concurrente: '.$process->getErrorOutput());
    }

    private function workerCode(): string
    {
        return <<<'PHP'
            $db = new PDO('mysql:host='.getenv('CRM_CDC16_SOURCE_HOST').';port='.(getenv('CRM_CDC16_SOURCE_PORT')?:3306).';dbname=kp_crm_cdc16_testing;charset=utf8mb4',
                getenv('CRM_CDC16_SOURCE_USER')?:'root',getenv('CRM_CDC16_SOURCE_PASSWORD'));
            $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            echo $db->query('SELECT CONNECTION_ID()')->fetchColumn()."\n";
            PHP;
    }

    private function connect(bool $replica = false, ?string $user = null, ?string $password = null): PDO
    {
        $prefix = $replica ? 'CRM_CDC16_REPLICA_' : 'CRM_CDC16_SOURCE_';
        $name = $replica ? 'kp_crm_cdc16_replica_testing' : CaptureV3::TEST_DATABASE;
        $db = new PDO('mysql:host='.getenv($prefix.'HOST').';port='.(getenv($prefix.'PORT') ?: '3306').';dbname='.$name.';charset=utf8mb4',
            $user ?? (getenv($prefix.'USER') ?: 'root'), $password ?? getenv($prefix.'PASSWORD'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        $db->exec("SET SESSION time_zone='+00:00'");

        return $db;
    }

    private function seedGraph(): void
    {
        foreach (array_filter(array_map('trim', explode(';', file_get_contents(base_path('tests/Fixtures/Cdc16/seed.sql'))))) as $sql) {
            $this->db->exec($sql);
        }
    }

    private function item(string $table, string $id = '101'): ?array
    {
        $query = $this->db->prepare('SELECT tabla,tipo_clave,fila_id,revision FROM crm_sync_dirty_v3 WHERE tabla=? AND tipo_clave=? AND fila_id=?');
        $query->execute([$table, $this->schema->manifest['tables'][$table]['key']['kind'], $id]);

        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function itemFrom(string $table, string $id, string $revision): array
    {
        return ['tabla' => $table, 'tipo_clave' => $this->schema->manifest['tables'][$table]['key']['kind'] ?? 'uint', 'fila_id' => $id, 'revision' => $revision];
    }

    private function businessValue(string $table, string $id, string $column): mixed
    {
        $query = $this->db->prepare("SELECT `{$column}` FROM `{$table}` WHERE id=?");
        $query->execute([$id]);

        return $query->fetchColumn();
    }

    private function deleteRow(string $table, string $id = '101'): void
    {
        $this->db->prepare("DELETE FROM `{$table}` WHERE id=?")->execute([$id]);
    }

    private function epoch(): string
    {
        return $this->db->query('SELECT epoch FROM crm_sync_state_v3 WHERE id=1')->fetchColumn();
    }

    private function ack(array $items, ?string $epoch = null): array
    {
        $statement = $this->db->prepare('CALL crm_sync_ack_batch_v3(?, ?)');
        try {
            $statement->execute([$epoch ?? $this->epoch(), json_encode($items, JSON_THROW_ON_ERROR)]);

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
    }

    private function reject(callable $operation, ?int $code = null): void
    {
        try {
            $operation();
            $this->fail('Se esperaba rechazo SQL.');
        } catch (PDOException $exception) {
            $this->assertContains((int) $exception->errorInfo[1], $code === null ? [1062, 1644] : [$code]);
        }
    }
}
