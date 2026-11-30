<?php

use App\Http\Controllers\SipBlocklistController;
use App\Http\Controllers\SipLogApiController;
use App\Http\Middleware\EnsureIsSystemAdmin;
use App\Http\Middleware\EnsureNotReadOnly;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Sin el grupo "web": el servidor PortaOne se autentica con token, no con sesión ni CSRF.
        then: function () {
            Route::post('/api/sip-logs', SipLogApiController::class)->middleware('throttle:120,1');
            Route::get('/api/sip-blocklist', SipBlocklistController::class)->middleware('throttle:30,1');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // TLS termina en el Nginx del host. Solo se acepta el esquema (http/https):
        // el puerto 8082 también es público, así que IP y host enviados no son fiables.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_PROTO);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'system-admin' => EnsureIsSystemAdmin::class,
            'not-read-only' => EnsureNotReadOnly::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
