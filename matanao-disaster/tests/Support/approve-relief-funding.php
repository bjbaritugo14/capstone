<?php

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

[$script, $officerId, $batchId, $ready, $start] = $argv;
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$request = Request::create('/dswd/budget-allocation/batches/'.$batchId.'/approve', 'POST', server: ['HTTP_ACCEPT' => 'application/json']);
$app->instance('request', $request);
DB::statement('PRAGMA busy_timeout = 5000');
Auth::setUser(User::findOrFail($officerId));
touch($ready);

$deadline = microtime(true) + 8;
while (! is_file($start)) {
    if (microtime(true) > $deadline) {
        exit(2);
    }
    usleep(10000);
    clearstatcache(true, $start);
}

$response = $kernel->handle($request);
$kernel->terminate($request, $response);
echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getStatusCode() === 422 ? json_decode($response->getContent(), true) : null], JSON_THROW_ON_ERROR);
