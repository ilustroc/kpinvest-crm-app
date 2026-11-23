<?php

return [
    'defer_mail_after_response' => env('WORKFLOW_DEFER_MAIL_AFTER_RESPONSE', false),
    'performance_log_enabled' => env('WORKFLOW_PERFORMANCE_LOG_ENABLED', false),
    'performance_log_channel' => env('WORKFLOW_PERFORMANCE_LOG_CHANNEL', 'workflow_performance'),
];
