<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$sig = App\Models\ApprovalSignature::where('leave_request_id', 22)->where('signature_image_path', 'signatures/22/6d7aad733f381a1e.png')->first();
echo $sig ? 'found' : 'not found';
echo PHP_EOL;
$svc = $app->make(App\Services\LeaveApprovalSignatureService::class);
$result = $svc->imageDataUrl($sig);
echo $result ? 'has image data url (length: ' . strlen($result) . ')' : 'no image data url';
echo PHP_EOL;
echo 'path: ' . $sig->signature_image_path . PHP_EOL;
echo 'realpath full: ' . (realpath(storage_path('app/' . $sig->signature_image_path)) ?: 'false') . PHP_EOL;
echo 'realpath base: ' . (realpath(storage_path('app/signatures')) ?: 'false') . PHP_EOL;
echo 'is_file: ' . (is_file(storage_path('app/' . $sig->signature_image_path)) ? 'yes' : 'no') . PHP_EOL;