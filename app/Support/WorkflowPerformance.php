<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

class WorkflowPerformance
{
    public static function measure(string $stage, array $context, callable $callback): mixed
    {
        $startedAt = hrtime(true);

        try {
            return $callback();
        } finally {
            if ((bool) config('workflow.performance_log_enabled', false)) {
                self::write($stage, $startedAt, $context);
            }
        }
    }

    public static function record(string $stage, int $startedAt, array $context = []): void
    {
        if (! (bool) config('workflow.performance_log_enabled', false)) {
            return;
        }

        self::write($stage, $startedAt, $context);
    }

    private static function write(string $stage, int $startedAt, array $context): void
    {
        try {
            Log::channel((string) config('workflow.performance_log_channel', 'workflow_performance'))
                ->info('WORKFLOW_STAGE_DURATION', $context + [
                    'stage' => $stage,
                    'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
                ]);
        } catch (\Throwable) {
            // La telemetría nunca debe cambiar el resultado del workflow.
        }
    }
}
