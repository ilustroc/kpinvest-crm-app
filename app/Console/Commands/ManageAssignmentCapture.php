<?php

namespace App\Console\Commands;

use App\Services\Cdc\AssignmentCapture;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ManageAssignmentCapture extends Command
{
    protected $signature = 'crm:cdc {action : install, status o disable}
        {--confirm-database= : Confirmar la base exacta para DDL con las escrituras pausadas}
        {--confirm-production= : En producción repetir la acción exacta, install o disable}';

    protected $description = 'Administra exclusivamente el piloto MariaDB de captura de asignaciones';

    public function handle(): int
    {
        $action = $this->argument('action');
        if (! in_array($action, ['install', 'status', 'disable'], true)) {
            $this->error('Acción CDC inválida.');

            return self::INVALID;
        }

        $connection = DB::connection();
        $database = (string) $connection->getDatabaseName();
        if ($action !== 'status' && $this->option('confirm-database') !== $database) {
            $this->error('Se requiere --confirm-database con el nombre exacto de la conexión.');

            return self::INVALID;
        }

        try {
            $capture = new AssignmentCapture($connection->getPdo(), $database, app()->environment());
            $result = match ($action) {
                'install' => $capture->install($this->option('confirm-production')),
                'status' => $capture->status(),
                'disable' => $capture->disable($this->option('confirm-production')),
            };
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $action === 'disable' || $result['ready'] ? self::SUCCESS : self::FAILURE;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
