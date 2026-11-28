<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$sigs = App\Models\ApprovalSignature::where('leave_request_id', 22)->get();
foreach ($sigs as $sig) {
    echo 'id: ' . $sig->id . ', hash: ' . substr($sig->signature_hash, 0, 12) . ', path: ' . $sig->signature_image_path . PHP_EOL;
    $svc = $app->make(App\Services\LeaveApprovalSignatureService::class);
    $result = $svc->imageDataUrl($sig);
    echo '  imageDataUrl: ' . ($result ? 'has data (length: ' . strlen($result) . ')' : 'null') . PHP_EOL;
}