<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$logs = App\Models\AuditLog::where('entity_type', 'leave_request')->where('entity_id', '22')->where('action', 'signature.image_failed')->get();
echo 'audit entries: ' . $logs->count() . PHP_EOL;
foreach ($logs as $log) {
    echo '  ' . $log->created_at . ': ' . json_encode($log->payload) . PHP_EOL;
}