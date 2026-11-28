<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

$user = App\Models\User::first();
echo "user_id: " . $user->id . PHP_EOL;
$token = $user->createToken('test')->plainTextToken;
echo "token: " . $token . PHP_EOL;