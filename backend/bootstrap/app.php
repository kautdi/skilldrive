<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => '/login');
        if ($trusted = env('TRUST_PROXIES')) {
            $middleware->trustProxies(at: $trusted);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->respond(function ($response) {
            if (!request()->is('api/*') || $response->getStatusCode() < 400) {
                return $response;
            }
            $status = $response->getStatusCode();
            $data = json_decode((string) $response->getContent(), true) ?: [];
            $message = $status === 500 ? 'Внутренняя ошибка сервера.' : ($data['message'] ?? 'Операция не выполнена.');
            $headers = array_intersect_key($response->headers->all(), array_flip(['retry-after', 'allow']));
            return response()->json([
                'code' => 'HTTP_'.$status, 'message' => $message, 'details' => $data['errors'] ?? (object) [],
                'request_id' => (string) Str::uuid(),
            ], $status, $headers);
        });
    })->create();
