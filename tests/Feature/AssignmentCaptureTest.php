<?php

namespace Tests\Feature;

use App\Imports\AsignacionImport;
use App\Models\User;
use App\Services\Asignacion\ClienteAssignmentService;
use App\Services\Cdc\AssignmentCapture;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AssignmentCaptureTest extends TestCase
{
    private PDO $source;

    private AssignmentCapture $capture;

    private const DATABASE = 'kp_crm_cdc_testing';

    protected function setUp(): void
    {
        parent::setUp();
        if (! getenv('CRM_CDC_TEST_HOST')) {
            $this->markTestSkipped('Configurar CRM_CDC_TEST_HOST para la base MariaDB sintética y desechable del piloto.');
        }
        config([
            'database.connections.cdc_test' => [
                'driver' => 'mysql',
                'host' => getenv('CRM_CDC_TEST_HOST'),
                'database' => self::DATABASE,
                'username' => getenv('CRM_CDC_TEST_USER') ?: 'root',
                'password' => getenv('CRM_CDC_TEST_PASSWORD') ?: '',
                'charset' => 'utf8mb4',
            ],
            'database.default' => 'cdc_test',
        ]);
        $this->source = DB::connection()->getPdo();
        $this->capture = new AssignmentCapture($this->source, self::DATABASE, 'testing');
        $this->capture->install();
    }

    public function test_dml_coalesces_assignment_changes_and_preserves_document_identifiers(): void
    {
        $this->source->beginTransaction();
        try {
            $id = $this->insertAssignment();
            $insert = $this->revision($id);
            $this->assertNotNull($insert);
            DB::table('asignar_clientes')->where('id', $id)->update(['estado' => 'aprobada']);
            $approve = $this->revision($id);
            $this->assertNotSame($insert, $approve);
            DB::table('asignar_clientes')->where('id', $id)->update(['estado' => 'rechazada']);
            $this->assertNotSame($approve, $this->revision($id));
            $this->assertDatabaseHas('asignar_clientes', ['id' => $id, 'numdoc' => '00012345', 'operacion' => '00110077']);
            $this->assertSame(1, DB::table('crm_sync_dirty')->where(['tabla' => 'asignar_clientes', 'fila_id' => $id])->count());
            $this->source->exec("DELETE FROM asignar_clientes WHERE id = {$id}");
            $this->assertDatabaseMissing('asignar_clientes', ['id' => $id]);
            $this->assertNotNull($this->revision($id));
        } finally {
            $this->source->rollBack();
        }
        $this->assertNull($this->revision($id));
    }

    public function test_fk_set_null_captures_the_child_and_parent_and_rolls_back_both(): void
    {
        $this->source->beginTransaction();
        try {
            $user = $this->insertUser();
            $account = DB::table('clientes_cuentas')->insertGetId(['numdoc' => '00012345']);
            $id = $this->insertAssignment(['solicitante_user_id' => $user, 'asesor_destino_user_id' => $user,
                'aprobado_por_user_id' => $user, 'cliente_cuenta_id' => $account]);
            $previous = $this->revision($id);
            $userRevision = $this->revision($user, 'users');
            // A secret-only edit in users neither changes the projection nor copies its value.
            DB::table('users')->where('id', $user)->update(['password' => 'synthetic-secret-changed']);
            $this->assertSame($userRevision, $this->revision($user, 'users'));

            DB::statement('SAVEPOINT before_deletes');
            DB::table('users')->where('id', $user)->delete();
            $afterUser = $this->revision($id);
            $this->assertNotSame($previous, $afterUser);
            $this->assertNotSame($userRevision, $this->revision($user, 'users'));
            DB::table('clientes_cuentas')->where('id', $account)->delete();
            $this->assertNotSame($afterUser, $this->revision($id));
            $this->assertDatabaseHas('asignar_clientes', ['id' => $id, 'solicitante_user_id' => null,
                'asesor_destino_user_id' => null, 'aprobado_por_user_id' => null, 'cliente_cuenta_id' => null]);
            DB::statement('ROLLBACK TO SAVEPOINT before_deletes');
            $this->assertSame($previous, $this->revision($id));
            $this->assertSame($userRevision, $this->revision($user, 'users'));
            $this->assertDatabaseHas('asignar_clientes', ['id' => $id, 'cliente_cuenta_id' => $account]);
        } finally {
            $this->source->rollBack();
        }
    }

    public function test_application_requests_decisions_and_csv_import_produce_pending_keys(): void
    {
        DB::beginTransaction();
        try {
            $advisor = User::findOrFail($this->insertUser());
            $admin = User::findOrFail($this->insertUser());
            $advisor->update(['name' => 'Asesor piloto '.uniqid()]);
            $admin->update(['role' => 'administrador']);
            $doc = '00074521';
            $ops = ['00090001', '00090002', '00090003'];
            foreach ($ops as $op) {
                DB::table('clientes_cuentas')->insert(['numdoc' => $doc, 'operacion' => $op]);
            }
            $service = app(ClienteAssignmentService::class);
            $requested = $service->requestManualAssignments($advisor, $doc, array_slice($ops, 0, 2), 'Solicitud piloto sintética');
            $approved = $requested->firstWhere('operacion', $ops[0]);
            $rejected = $requested->firstWhere('operacion', $ops[1]);
            $approvedBefore = $this->revision($approved->id);
            $rejectedBefore = $this->revision($rejected->id);
            $this->assertNotNull($approvedBefore);
            $this->assertNotNull($rejectedBefore);
            $this->assertSame('aprobada', $service->approve($admin, $approved)->estado);
            $this->assertSame('rechazada', $service->reject($admin, $rejected, 'Motivo de prueba')->estado);
            $this->assertNotSame($approvedBefore, $this->revision($approved->id));
            $this->assertNotSame($rejectedBefore, $this->revision($rejected->id));

            $csv = UploadedFile::fake()->createWithContent('asignaciones.csv', "NUMDOC,OPERACION,NAME\n{$doc},{$ops[2]},{$advisor->name}\n");
            [$imported, $skipped, $errors] = app(AsignacionImport::class)->execute($csv->getPathname(), $admin->id);
            $this->assertSame([1, 0, []], [$imported, $skipped, $errors]);
            $imported = DB::table('asignar_clientes')->where(['numdoc' => $doc, 'operacion' => $ops[2]])->first();
            $this->assertSame('carga_masiva', $imported->origen);
            $this->assertSame('aprobada', $imported->estado);
            $this->assertNotNull($this->revision($imported->id));
        } finally {
            DB::rollBack();
        }
    }

    public function test_read_committed_parent_delete_waits_for_concurrent_child_and_marks_indirect_change(): void
    {
        $user = $this->insertUser();
        $this->source->beginTransaction();
        $process = null;
        try {
            $id = $this->insertAssignment(['solicitante_user_id' => $user]);
            $insertRevision = $this->revision($id);
            $process = $this->startWrite("DELETE FROM users WHERE id = {$user}", expectBlocked: true);
            $this->source->commit();
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $this->assertDatabaseHas('asignar_clientes', ['id' => $id, 'solicitante_user_id' => null]);
            $this->assertNotSame($insertRevision, $this->revision($id));
        } finally {
            if ($this->source->inTransaction()) {
                $this->source->rollBack();
            }
            $process?->stop();
        }
    }

    public function test_concurrent_revisions_cannot_be_acknowledged_by_a_stale_reader(): void
    {
        $id = $this->insertAssignment();
        $initial = $this->revision($id);
        $this->source->beginTransaction();
        $process = null;
        try {
            DB::table('asignar_clientes')->where('id', $id)->update(['name' => 'first writer']);
            $first = $this->revision($id);
            $this->assertNotSame($initial, $first);
            $process = $this->startWrite("UPDATE asignar_clientes SET name = 'second writer' WHERE id = {$id}", expectBlocked: true);
            $this->source->commit();
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $current = $this->revision($id);
            $this->assertNotSame($first, $current);
            $this->assertSame(0, $this->ack($id, $first));
            $this->assertSame($current, $this->revision($id));
            $this->assertSame(1, $this->ack($id, $current));
            $this->assertSame(0, $this->ack($id, $current));
        } finally {
            if ($this->source->inTransaction()) {
                $this->source->rollBack();
            }
            $process?->stop();
        }
    }

    public function test_bootstrap_snapshot_keeps_later_changes_and_destination_rollback_leaves_source_pending(): void
    {
        $id = $this->insertAssignment();
        $destination = $this->peer();
        $destination->exec('CREATE TEMPORARY TABLE replica_fixture (id BIGINT UNSIGNED PRIMARY KEY, estado VARCHAR(20)) ENGINE=InnoDB');
        $destination->exec('CREATE TEMPORARY TABLE control_fixture (revision CHAR(36) PRIMARY KEY) ENGINE=InnoDB');

        $this->source->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->source->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            $process = $this->startWrite("UPDATE asignar_clientes SET estado = 'aprobada' WHERE id = {$id}");
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            $snapshotState = DB::table('asignar_clientes')->where('id', $id)->value('estado');
            $this->assertSame('pendiente', $snapshotState);
            $destination->exec("INSERT INTO replica_fixture VALUES ({$id}, 'pendiente')");
        } finally {
            $this->source->exec('COMMIT');
        }

        $revision = $this->revision($id);
        $this->assertNotNull($revision);
        $state = DB::table('asignar_clientes')->where('id', $id)->value('estado');
        $this->assertSame('aprobada', $state);
        $apply = function () use ($destination, $revision, $id, $state): void {
            $destination->prepare('UPDATE replica_fixture SET estado = ? WHERE id = ? AND estado <> ?')->execute([$state, $id, $state]);
            $destination->prepare('INSERT IGNORE INTO control_fixture VALUES (?)')->execute([$revision]);
        };
        $destination->beginTransaction();
        $apply();
        $destination->rollBack();
        $this->assertSame('pendiente', $destination->query('SELECT estado FROM replica_fixture')->fetchColumn());
        $this->assertSame($revision, $this->revision($id));

        foreach ([1, 2] as $_) {
            // Simulate destination commit with lost source ACK, then replay.
            $destination->beginTransaction();
            $apply();
            $destination->commit();
        }
        $this->assertSame('aprobada', $destination->query('SELECT estado FROM replica_fixture')->fetchColumn());
        $this->assertSame(1, (int) $destination->query('SELECT COUNT(*) FROM control_fixture')->fetchColumn());
        $this->assertSame(1, $this->ack($id, $revision));
    }

    public function test_installation_recovers_missing_triggers_and_disable_preserves_pending_rows(): void
    {
        $id = $this->insertAssignment();
        $initial = $this->capture->status();
        $this->assertSame($initial['epoch'], $this->capture->install()['epoch']);
        $revision = $this->revision($id);
        $this->source->exec('DROP TRIGGER crm_cdc_v1_asignar_clientes_ai');
        try {
            $this->assertFalse($this->capture->status()['ready']);
            $this->assertContains('crm_cdc_v1_asignar_clientes_ai', $this->capture->status()['missing']);
            $restored = $this->capture->install();
            $this->assertTrue($restored['ready']);
            $this->assertNotSame($initial['epoch'], $restored['epoch']);
            $this->assertSame(0, $this->ack($id, $revision, $initial['epoch']));
            $this->assertSame($revision, $this->revision($id));

            $disabled = $this->capture->disable();
            $this->assertFalse($disabled['ready']);
            $this->assertCount(0, $disabled['installed_triggers']);
            $this->assertSame(0, $this->ack($id, $revision));
            $this->assertSame($revision, $this->revision($id));
        } finally {
            $this->capture->install();
        }
    }

    public function test_installer_rejects_unauthorized_names_and_actual_database_mismatch(): void
    {
        foreach (['u480021566_kpinvest_bd', 'u480021566_prueba', 'u480021566_kpinvest_bd_backup'] as $wrongName) {
            try {
                new AssignmentCapture($this->source, $wrongName, 'testing');
                $this->fail('El instalador aceptó una base distinta.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('base', $exception->getMessage());
            }
        }
        $this->artisan('crm:cdc', ['action' => 'disable'])->assertExitCode(2);
    }

    public function test_production_named_fixture_requires_both_confirmations_and_preserves_history_and_queue(): void
    {
        if (getenv('CRM_CDC_TEST_PRODUCTION_SCHEMA') !== '1') {
            $this->markTestSkipped('Preparar la base de nombre productivo únicamente en el servidor sintético desechable.');
        }

        $database = 'u480021566_kpinvest_bd';
        $connection = array_replace(config('database.connections.cdc_test'), ['database' => $database]);
        config(['database.connections.cdc_production_fixture' => $connection]);
        $fixture = DB::connection('cdc_production_fixture');
        $this->assertTrue($fixture->getSchemaBuilder()->hasTable('crm_cdc_isolated_fixture'), 'Falta la marca de la base sintética.');
        $this->assertFalse($fixture->getSchemaBuilder()->hasTable('crm_sync_dirty'), 'Usar una base sintética recién migrada.');
        DB::setDefaultConnection('cdc_production_fixture');
        try {
            $historicalId = $this->insertAssignment(['estado' => 'aprobada', 'name' => 'Histórico sintético']);
            $historical = DB::table('asignar_clientes')->find($historicalId);
            $this->artisan('crm:cdc', ['action' => 'status'])->assertExitCode(1);
            $this->artisan('crm:cdc', [
                'action' => 'install', '--confirm-production' => 'install',
            ])->expectsOutput('Se requiere --confirm-database con el nombre exacto de la conexión.')->assertExitCode(2);
            foreach ([[], ['--confirm-production' => 'disable'], ['--confirm-production' => 'Install']] as $option) {
                $this->artisan('crm:cdc', ['action' => 'install', '--confirm-database' => $database] + $option)
                    ->expectsOutput('El DDL en producción requiere --confirm-production=install.')->assertExitCode(1);
            }
            $this->assertFalse($fixture->getSchemaBuilder()->hasTable('crm_sync_dirty'));
            $this->assertFalse($fixture->getSchemaBuilder()->hasTable('crm_sync_state'));
            $this->assertEquals($historical, DB::table('asignar_clientes')->find($historicalId));

            $this->artisan('crm:cdc', [
                'action' => 'install', '--confirm-database' => $database, '--confirm-production' => 'install',
            ])->assertExitCode(0);
            $this->assertSame(0, DB::table('crm_sync_dirty')->count());
            $this->assertEquals($historical, DB::table('asignar_clientes')->find($historicalId));
            $id = $this->insertAssignment();
            $revision = $this->revision($id);
            $this->assertNotNull($revision);
            $state = DB::table('crm_sync_state')->first();

            $this->artisan('crm:cdc', ['action' => 'status'])->assertExitCode(0);
            foreach ([[], ['--confirm-production' => 'install']] as $option) {
                $this->artisan('crm:cdc', ['action' => 'disable', '--confirm-database' => $database] + $option)
                    ->expectsOutput('El DDL en producción requiere --confirm-production=disable.')->assertExitCode(1);
            }
            $this->assertSame($revision, $this->revision($id));
            $this->assertEquals($state, DB::table('crm_sync_state')->first());
            $this->artisan('crm:cdc', ['action' => 'status'])->assertExitCode(0);

            $this->artisan('crm:cdc', [
                'action' => 'disable', '--confirm-database' => $database, '--confirm-production' => 'disable',
            ])->assertExitCode(0);
            $status = (new AssignmentCapture($fixture->getPdo(), $database, 'testing'))->status();
            $this->assertFalse($status['ready']);
            $this->assertSame([], $status['installed_triggers']);
            $this->assertSame($revision, $this->revision($id));
            $this->assertEquals($historical, DB::table('asignar_clientes')->find($historicalId));
        } finally {
            DB::setDefaultConnection('cdc_test');
        }
    }

    public function test_ack_consumer_has_no_direct_writes_or_secret_access(): void
    {
        $id = $this->insertAssignment();
        $revision = $this->revision($id);
        $username = uniqid('cdc_consumer_');
        $password = bin2hex(random_bytes(16));
        $account = "'{$username}'@'%'";
        $this->source->exec("CREATE USER {$account} IDENTIFIED BY '{$password}'");
        try {
            $database = self::DATABASE;
            $this->source->exec("GRANT SELECT ON {$database}.crm_sync_dirty TO {$account}");
            $this->source->exec("GRANT SELECT (id, name, role, active) ON {$database}.users TO {$account}");
            $this->source->exec("GRANT EXECUTE ON PROCEDURE {$database}.crm_sync_ack_v1 TO {$account}");
            $consumer = new PDO('mysql:host='.getenv('CRM_CDC_TEST_HOST').';dbname='.$database, $username, $password);
            $this->assertNotFalse($consumer->query('SELECT id, name, role, active FROM users LIMIT 1'));
            foreach (['SELECT password FROM users', 'DELETE FROM crm_sync_dirty', 'UPDATE asignar_clientes SET estado = estado'] as $sql) {
                try {
                    $consumer->exec($sql);
                    $this->fail('La cuenta consumidora ejecutó SQL no autorizado.');
                } catch (PDOException $exception) {
                    $this->assertContains((int) $exception->errorInfo[1], [1142, 1143]);
                }
            }
            $ack = $consumer->prepare('CALL crm_sync_ack_v1(?, ?, ?, ?)');
            $ack->execute([$this->capture->status()['epoch'], 'asignar_clientes', $id, $revision]);
            $this->assertSame(1, (int) $ack->fetchColumn());
            $ack->closeCursor();
            $this->assertNull($this->revision($id));
        } finally {
            $this->source->exec("DROP USER {$account}");
        }
    }

    public function test_bulk_insert_captures_each_row_and_reports_local_overhead(): void
    {
        $rows = array_fill(0, 1000, ['numdoc' => '00083456', 'operacion' => '00000999', 'estado' => 'aprobada']);
        $measure = function (bool $enabled) use ($rows): array {
            $times = [];
            for ($i = 0; $i < 5; $i++) {
                $this->source->beginTransaction();
                try {
                    $start = hrtime(true);
                    DB::table('asignar_clientes')->insert($rows);
                    $times[] = (hrtime(true) - $start) / 1e6;
                    $this->assertSame($enabled ? 1000 : 0, DB::table('crm_sync_dirty as d')
                        ->join('asignar_clientes as a', 'a.id', '=', 'd.fila_id')
                        ->where('d.tabla', 'asignar_clientes')->where('a.numdoc', '00083456')->count());
                } finally {
                    $this->source->rollBack();
                }
            }
            sort($times);

            return $times;
        };
        $this->capture->disable();
        try {
            $baseline = $measure(false);
        } finally {
            $this->capture->install();
        }
        $enabled = $measure(true);
        fwrite(STDOUT, sprintf("\nCDC bulk SQL local (5×1000): median %.2f ms / %.2f ms; max %.2f ms / %.2f ms (off/on)\n",
            $baseline[2], $enabled[2], $baseline[4], $enabled[4]));
    }

    public function test_bulk_csv_import_reports_local_end_to_end_overhead(): void
    {
        $advisor = User::findOrFail($this->insertUser());
        $advisor->update(['name' => 'Asesor CSV '.uniqid()]);
        $doc = str_pad((string) $advisor->id, 8, '0', STR_PAD_LEFT);
        $accounts = [];
        $lines = ['NUMDOC,OPERACION,NAME'];
        foreach (range(1, 1000) as $index) {
            $operation = sprintf('000%08d', $index);
            $accounts[] = ['numdoc' => $doc, 'operacion' => $operation];
            $lines[] = "{$doc},{$operation},{$advisor->name}";
        }
        DB::table('clientes_cuentas')->insert($accounts);
        $csv = UploadedFile::fake()->createWithContent('asignaciones.csv', implode("\n", $lines));
        $importer = app(AsignacionImport::class);
        $measure = function () use ($importer, $csv, $advisor): float {
            $times = [];
            for ($i = 0; $i < 3; $i++) {
                DB::beginTransaction();
                try {
                    $start = hrtime(true);
                    $result = $importer->execute($csv->getPathname(), $advisor->id);
                    $times[] = (hrtime(true) - $start) / 1e6;
                    $this->assertSame([1000, 0, []], array_slice($result, 0, 3));
                } finally {
                    DB::rollBack();
                }
            }
            sort($times);

            return $times[1];
        };
        $this->capture->disable();
        try {
            $baseline = $measure();
        } finally {
            $this->capture->install();
        }
        fwrite(STDOUT, sprintf("\nCDC CSV local (3×1000): median %.2f ms / %.2f ms (off/on)\n", $baseline, $measure()));
    }

    private function insertAssignment(array $extra = []): int
    {
        return DB::table('asignar_clientes')->insertGetId($extra + [
            'numdoc' => '00012345', 'operacion' => '00110077', 'estado' => 'pendiente',
        ]);
    }

    private function insertUser(): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Usuario sintético', 'email' => uniqid('cdc_', true).'@example.test',
            'role' => 'asesor', 'password' => 'synthetic-secret',
        ]);
    }

    private function revision(int $id, string $table = 'asignar_clientes'): ?string
    {
        return DB::table('crm_sync_dirty')->where(['tabla' => $table, 'fila_id' => $id])->value('revision');
    }

    private function ack(int $id, string $revision, ?string $epoch = null): int
    {
        $statement = $this->source->prepare('CALL crm_sync_ack_v1(?, ?, ?, ?)');
        $statement->execute([$epoch ?? $this->capture->status()['epoch'], 'asignar_clientes', $id, $revision]);
        $confirmed = (int) $statement->fetchColumn();
        $statement->closeCursor();

        return $confirmed;
    }

    private function peer(): PDO
    {
        return new PDO('mysql:host='.getenv('CRM_CDC_TEST_HOST').';dbname='.self::DATABASE,
            getenv('CRM_CDC_TEST_USER') ?: 'root', getenv('CRM_CDC_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function startWrite(string $sql, bool $expectBlocked = false): Process
    {
        $worker = <<<'PHP'
            $pdo = new PDO('mysql:host='.getenv('CRM_CDC_TEST_HOST').';dbname=kp_crm_cdc_testing',
                getenv('CRM_CDC_TEST_USER') ?: 'root', getenv('CRM_CDC_TEST_PASSWORD') ?: '');
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            echo $pdo->query('SELECT CONNECTION_ID()')->fetchColumn()."\n";
            $pdo->exec($argv[1]);
            PHP;
        $process = new Process([PHP_BINARY, '-r', $worker, $sql], timeout: 10);
        $process->start();
        try {
            $this->assertTrue($process->waitUntil(fn ($type, $output) => $type === Process::OUT && str_contains($output, "\n")), $process->getErrorOutput());
            if ($expectBlocked) {
                $query = $this->peer()->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ? AND INFO = ?');
                $limit = microtime(true) + 2;
                do {
                    $query->execute([(int) $process->getOutput(), $sql]);
                    if ((int) $query->fetchColumn() === 1) {
                        return $process;
                    }
                    usleep(10_000);
                } while (microtime(true) < $limit && $process->isRunning());
                $this->fail('No se observó la segunda escritura esperando a la transacción.');
            }
        } catch (\Throwable $exception) {
            $process->stop();
            throw $exception;
        }

        return $process;
    }
}
