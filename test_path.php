<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

echo storage_path('app/signatures/22/6d7aad733f381a1e.png') . PHP_EOL;
echo 'exists: ' . (file_exists(storage_path('app/signatures/22/6d7aad733f381a1e.png')) ? 'yes' : 'no') . PHP_EOL;