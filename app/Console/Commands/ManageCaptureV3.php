<?php

namespace App\Console\Commands;

use App\Services\Cdc\CaptureV3;
use App\Services\Cdc\CaptureV3Schema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ManageCaptureV3 extends Command
{
    protected $signature = 'crm:cdc-v3 {action : diagnose, install o disable}
        {--confirm-database= : Confirmar base exacta con los escritores pausados}
        {--confirm-production= : Repetir install o disable para DDL en producción}';

    protected $description = 'Administra la captura versionada CDC-16';

    public function handle(CaptureV3Schema $schema): int
    {
        $action = $this->argument('action');
        if (! in_array($action, ['diagnose', 'install', 'disable'], true)) {
            $this->error('Acción CDC-16 inválida.');

            return self::INVALID;
        }
        $connection = DB::connection();
        $database = (string) $connection->getDatabaseName();
        if ($action !== 'diagnose' && $this->option('confirm-database') !== $database) {
            $this->error('Se requiere --confirm-database con la base exacta.');

            return self::INVALID;
        }
        try {
            $capture = new CaptureV3($connection->getPdo(), $database, app()->environment(), $schema);
            $report = match ($action) {
                'diagnose' => $capture->diagnose(),
                'install' => $capture->install($this->option('confirm-production')),
                'disable' => $capture->disable($this->option('confirm-production')),
            };
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            $success = $action === 'disable'
                ? $report['triggers'] === [] && $report['drift'] === []
                : $report['ready'];

            return $success ? self::SUCCESS : self::FAILURE;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
