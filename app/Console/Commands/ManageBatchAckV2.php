<?php

namespace App\Console\Commands;

use App\Services\Cdc\BatchAckV2;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ManageBatchAckV2 extends Command
{
    protected $signature = 'crm:cdc-ack-v2 {action : diagnose, install o rollback}
        {--confirm-database= : Base piloto exacta para instalar o retirar ACK v2}';

    protected $description = 'Administra únicamente el ACK batch v2 del piloto CDC';

    public function handle(): int
    {
        $action = $this->argument('action');
        if (! in_array($action, ['diagnose', 'install', 'rollback'], true)) {
            $this->error('Acción ACK v2 inválida.');

            return self::INVALID;
        }
        $connection = DB::connection();
        $database = (string) $connection->getDatabaseName();
        if ($action !== 'diagnose' && $this->option('confirm-database') !== $database) {
            $this->error('Se requiere --confirm-database con la base exacta.');

            return self::INVALID;
        }
        try {
            $admin = new BatchAckV2($connection->getPdo(), $database, app()->environment());
            $result = match ($action) {
                'diagnose' => $admin->diagnose(),
                'install' => $admin->install(),
                'rollback' => $admin->rollback(),
            };
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $action === 'diagnose' && ! $result['ready_to_install'] ? self::FAILURE : self::SUCCESS;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
