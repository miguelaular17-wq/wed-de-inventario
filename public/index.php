<?php
$inicioGlobal = microtime(true);

/**
 * Front controller de Laravel.
 * Requiere un proyecto Laravel completo con vendor instalado.
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$response = $kernel->handle(
    $request = Illuminate\Http\Request::capture()
);

$duracionMs = round((microtime(true) - $inicioGlobal) * 1000, 2);
if ($duracionMs >= 1000) {
    \Illuminate\Support\Facades\Log::warning('SLOW REQUEST (' . $request->method() . ' ' . $request->path() . '): ' . $duracionMs . ' ms');
}

$response->send();

$kernel->terminate($request, $response);
