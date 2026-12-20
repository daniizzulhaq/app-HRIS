<?php

use App\Http\Middleware\RoleAccess;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT,
        );
        $middleware->alias(['role' => RoleAccess::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (QueryException $e, Request $request) {
            if (! $request->isMethodSafe() && $e->getCode() === '23000') {
                return back()->withInput($request->except(['password', 'password_confirmation', 'current_password']))->withErrors(['data' => 'Data sudah digunakan atau terhubung ke riwayat lain. Periksa data dan gunakan pembaruan status.']);
            }
        });
    })->create();
