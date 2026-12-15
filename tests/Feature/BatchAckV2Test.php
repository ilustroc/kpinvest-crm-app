<?php

namespace Tests\Feature;

use App\Services\Cdc\BatchAckV2;
use App\Services\Cdc\AssignmentCaptureSchema;
use PDO;
use PDOException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class BatchAckV2Test extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        parent::setUp();
        if (! getenv('CRM_ACK_V2_TEST_HOST')) {
            $this->markTestSkipped('Se requiere MariaDB 11.8.9 desechable.');
        }
        $host = getenv('CRM_ACK_V2_TEST_HOST');
        $port = getenv('CRM_ACK_V2_TEST_PORT') ?: '3306';
        $root = new PDO("mysql:host={$host};port={$port}", getenv('CRM_ACK_V2_TEST_USER') ?: 'root', getenv('CRM_ACK_V2_TEST_PASSWORD'));
        $root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $root->exec('CREATE DATABASE IF NOT EXISTS kp_crm_cdc_testing');
        $this->db = new PDO("mysql:host={$host};port={$port};dbname=kp_crm_cdc_testing", getenv('CRM_ACK_V2_TEST_USER') ?: 'root', getenv('CRM_ACK_V2_TEST_PASSWORD'));
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE IF NOT EXISTS crm_sync_state (id TINYINT PRIMARY KEY, epoch CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, capture_active TINYINT NOT NULL) ENGINE=InnoDB');
        $this->db->exec('CREATE TABLE IF NOT EXISTS crm_sync_dirty (tabla VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, fila_id BIGINT UNSIGNED NOT NULL, revision CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, fecha_utc DATETIME(6) NOT NULL, PRIMARY KEY(tabla,fila_id), UNIQUE KEY crm_sync_revision(revision)) ENGINE=InnoDB');
        $this->db->exec('DELETE FROM crm_sync_dirty');
        $this->db->exec("INSERT INTO crm_sync_state VALUES (1,'00000000-0000-0000-0000-000000000001',1) ON DUPLICATE KEY UPDATE epoch=VALUES(epoch),capture_active=1");
        if ((int) $this->db->query("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='crm_sync_ack_v1'")->fetchColumn() === 0) {
            $this->db->exec(AssignmentCaptureSchema::createAckSql());
        }
    }

    private function admin(): BatchAckV2
    {
        return new BatchAckV2($this->db, 'kp_crm_cdc_testing', 'testing');
    }

    private function seedDirty(int $count): array
    {
        $items = [];
        $insert = $this->db->prepare('INSERT INTO crm_sync_dirty VALUES (?, ?, ?, UTC_TIMESTAMP(6))');
        for ($i = 1; $i <= $count; $i++) {
            $revision = sprintf('%08d-0000-0000-0000-%012d', $i, $i);
            $insert->execute(['clientes_cuentas', $i, $revision]);
            $items[] = ['tabla' => 'clientes_cuentas', 'fila_id' => (string) $i, 'revision' => $revision];
        }

        return $items;
    }

    private function callAck(array $items, string $epoch = '00000000-0000-0000-0000-000000000001'): array
    {
        $query = $this->db->prepare('CALL crm_sync_ack_batch_v2(?, ?)');
        $query->execute([$epoch, json_encode($items, JSON_THROW_ON_ERROR)]);
        $result = $query->fetchAll(PDO::FETCH_ASSOC);
        $query->closeCursor();

        return $result;
    }

    public function test_install_is_additive_idempotent_and_rollback_is_limited(): void
    {
        $items = $this->seedDirty(1);
        $before = $this->db->query('SELECT * FROM crm_sync_state')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertTrue($this->admin()->install()['compatible']);
        $this->assertTrue($this->admin()->install()['compatible']);
        $this->assertSame($before, $this->db->query('SELECT * FROM crm_sync_state')->fetchAll(PDO::FETCH_ASSOC));
        $this->assertSame($items[0]['revision'], $this->db->query('SELECT revision FROM crm_sync_dirty')->fetchColumn());
        $this->assertFalse($this->admin()->rollback()['installed']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM crm_sync_dirty')->fetchColumn());
        $this->assertTrue($this->admin()->install()['compatible']);
    }

    /** @dataProvider sizes */
    public function test_ack_sizes(int $size): void
    {
        $this->admin()->install();
        $items = $this->seedDirty($size);
        $result = $this->callAck($items);
        $this->assertCount($size, $result);
        foreach ($result as $index => $row) {
            $this->assertSame('2', (string) $row['contract_version']);
            $this->assertSame((string) ($index + 1), (string) $row['idx']);
            $this->assertSame($items[$index]['revision'], $row['revision']);
            $this->assertSame('confirmed', $row['status']);
        }
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM crm_sync_dirty')->fetchColumn());
        $this->assertSame('already_absent', $this->callAck([$items[0]])[0]['status']);
    }

    public static function sizes(): array
    {
        return [[1], [100], [500]];
    }

    public function test_identity_epoch_inactive_and_malformed_are_fail_closed(): void
    {
        $this->admin()->install();
        $items = $this->seedDirty(2);
        $wrong = $items[0];
        $wrong['revision'] = 'ffffffff-ffff-ffff-ffff-ffffffffffff';
        $this->assertSame('superseded', $this->callAck([$wrong])[0]['status']);
        $this->assertSame('already_absent', $this->callAck([['tabla' => 'users', 'fila_id' => '1', 'revision' => $items[0]['revision']]])[0]['status']);
        $this->assertSame('pending_epoch_check', $this->callAck($items, 'ffffffff-ffff-ffff-ffff-ffffffffffff')[0]['status']);
        $this->db->exec('UPDATE crm_sync_state SET capture_active=0');
        $this->assertSame('pending_epoch_check', $this->callAck($items)[0]['status']);
        $this->db->exec('UPDATE crm_sync_state SET capture_active=1');
        foreach ([[$items[0], $items[0]], [$items[0], ['tabla' => 'users', 'fila_id' => '1junk', 'revision' => $items[0]['revision']]], []] as $invalid) {
            try {
                $this->callAck($invalid);
                $this->fail('Solicitud inválida aceptada.');
            } catch (PDOException $expected) {
                $this->assertNotEmpty($expected->getMessage());
            }
            $this->assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM crm_sync_dirty')->fetchColumn());
        }
    }

    public function test_transaction_failure_rolls_back_every_ack(): void
    {
        $this->admin()->install();
        $items = $this->seedDirty(2);
        $this->db->exec("CREATE TRIGGER ack_v2_test_fail BEFORE DELETE ON crm_sync_dirty FOR EACH ROW
            BEGIN IF OLD.fila_id = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'; END IF; END");
        try {
            try {
                $this->callAck($items);
                $this->fail('El procedimiento ignoró el error transaccional.');
            } catch (PDOException $expected) {
                $this->assertStringContainsString('fixture failure', $expected->getMessage());
            }
            $this->assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM crm_sync_dirty')->fetchColumn());
        } finally {
            $this->db->exec('DROP TRIGGER ack_v2_test_fail');
        }
    }

    public function test_existing_v1_is_unchanged_and_still_callable(): void
    {
        $this->db->exec('DROP PROCEDURE IF EXISTS crm_sync_ack_v1');
        $this->db->exec(AssignmentCaptureSchema::createAckSql());
        $before = $this->db->query("SELECT ROUTINE_DEFINITION FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='crm_sync_ack_v1'")->fetchColumn();
        $this->admin()->install();
        $after = $this->db->query("SELECT ROUTINE_DEFINITION FROM information_schema.ROUTINES
            WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='crm_sync_ack_v1'")->fetchColumn();
        $this->assertSame($before, $after);
        $item = $this->seedDirty(1)[0];
        $query = $this->db->prepare('CALL crm_sync_ack_v1(?, ?, ?, ?)');
        $query->execute(['00000000-0000-0000-0000-000000000001', $item['tabla'], $item['fila_id'], $item['revision']]);
        $this->assertSame('1', (string) $query->fetchColumn());
        $query->closeCursor();
    }

    public function test_definition_drift_is_not_replaced(): void
    {
        $this->admin()->rollback();
        $this->db->exec('CREATE PROCEDURE crm_sync_ack_batch_v2() SELECT 1');
        try {
            $this->assertFalse($this->admin()->diagnose()['compatible']);
            $this->expectException(\RuntimeException::class);
            $this->admin()->install();
        } finally {
            $this->db->exec('DROP PROCEDURE crm_sync_ack_batch_v2');
            $this->admin()->install();
        }
    }

    public function test_consumer_can_execute_without_direct_dirty_delete(): void
    {
        $this->admin()->install();
        $item = $this->seedDirty(1)[0];
        $user = 'ack_fixture_'.bin2hex(random_bytes(4));
        $password = bin2hex(random_bytes(16));
        $account = "'{$user}'@'%'";
        $this->db->exec("CREATE USER {$account} IDENTIFIED BY '{$password}'");
        try {
            $this->db->exec("GRANT EXECUTE ON PROCEDURE kp_crm_cdc_testing.crm_sync_ack_batch_v2 TO {$account}");
            $consumer = new PDO('mysql:host='.getenv('CRM_ACK_V2_TEST_HOST').';port='.(getenv('CRM_ACK_V2_TEST_PORT') ?: '3306').';dbname=kp_crm_cdc_testing', $user, $password);
            $consumer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            try {
                $consumer->exec('DELETE FROM crm_sync_dirty WHERE fila_id=1');
                $this->fail('El consumidor recibió DELETE directo.');
            } catch (PDOException $expected) {
                $this->assertNotEmpty($expected->getMessage());
            }
            $query = $consumer->prepare('CALL crm_sync_ack_batch_v2(?, ?)');
            $query->execute(['00000000-0000-0000-0000-000000000001', json_encode([$item], JSON_THROW_ON_ERROR)]);
            $this->assertSame('confirmed', $query->fetch(PDO::FETCH_ASSOC)['status']);
            $query->closeCursor();
            $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM crm_sync_dirty')->fetchColumn());
        } finally {
            $this->db->exec("DROP USER {$account}");
        }
    }

    public function test_concurrent_replacement_preserves_the_new_revision(): void
    {
        $this->admin()->install();
        $item = $this->seedDirty(1)[0];
        $newRevision = 'ffffffff-ffff-ffff-ffff-ffffffffffff';
        $this->db->beginTransaction();
        $this->db->prepare('UPDATE crm_sync_dirty SET revision=? WHERE tabla=? AND fila_id=?')
            ->execute([$newRevision, $item['tabla'], $item['fila_id']]);
        $code = <<<'PHP'
            $db=new PDO('mysql:host='.$argv[1].';port='.$argv[2].';dbname=kp_crm_cdc_testing',$argv[3],$argv[4]);
            $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
            for($try=0;$try<3;$try++){
                try {
                    $q=$db->prepare('CALL crm_sync_ack_batch_v2(?,?)');
                    $q->execute(['00000000-0000-0000-0000-000000000001',$argv[5]]);
                    echo json_encode($q->fetch(PDO::FETCH_ASSOC));
                    exit(0);
                } catch(PDOException $e) {
                    if(!in_array((int)($e->errorInfo[1]??0),[1020,1205,1213],true) || $try===2) throw $e;
                    usleep(25000);
                }
            }
            PHP;
        $process = new Process([PHP_BINARY, '-r', $code, getenv('CRM_ACK_V2_TEST_HOST'), getenv('CRM_ACK_V2_TEST_PORT') ?: '3306',
            getenv('CRM_ACK_V2_TEST_USER') ?: 'root', getenv('CRM_ACK_V2_TEST_PASSWORD'), json_encode([$item], JSON_THROW_ON_ERROR)]);
        try {
            $process->start();
            usleep(150000);
            $this->assertTrue($process->isRunning(), 'El ACK debía esperar la revisión bloqueada.');
            $this->db->commit();
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame('superseded', json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['status']);
            $this->assertSame($newRevision, $this->db->query('SELECT revision FROM crm_sync_dirty')->fetchColumn());
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
        }
    }

    public function test_scoped_definer_without_set_user_can_install(): void
    {
        $this->admin()->rollback();
        $user = 'ack_owner_'.bin2hex(random_bytes(4));
        $password = bin2hex(random_bytes(16));
        $account = "'{$user}'@'%'";
        $this->db->exec("CREATE USER {$account} IDENTIFIED BY '{$password}'");
        try {
            $this->db->exec("GRANT CREATE ROUTINE, CREATE TEMPORARY TABLES, SELECT, DELETE, ALTER ROUTINE ON kp_crm_cdc_testing.* TO {$account}");
            $owner = new PDO('mysql:host='.getenv('CRM_ACK_V2_TEST_HOST').';port='.(getenv('CRM_ACK_V2_TEST_PORT') ?: '3306').';dbname=kp_crm_cdc_testing', $user, $password);
            $owner->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $admin = new BatchAckV2($owner, 'kp_crm_cdc_testing', 'testing');
            $this->assertSame([], $admin->diagnose()['missing_install_privileges']);
            $this->assertTrue($admin->install()['compatible']);
            $this->assertFalse($admin->rollback()['installed']);
        } finally {
            $this->db->exec('DROP PROCEDURE IF EXISTS crm_sync_ack_batch_v2');
            $this->db->exec("DROP USER {$account}");
            $this->admin()->install();
        }
    }
}


