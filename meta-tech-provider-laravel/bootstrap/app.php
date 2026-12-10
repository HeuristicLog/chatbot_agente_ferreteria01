<?php

use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Support\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeadersMiddleware::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error(
                    'AUTH_UNAUTHENTICATED',
                    'auth',
                    'Tu sesión expiró o no estás autenticado. Inicia sesión nuevamente.',
                    401,
                    'Inicia sesión con tu correo y contraseña.'
                );
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error(
                    'RATE_LIMIT_EXCEEDED',
                    'auth',
                    'Has superado el límite de solicitudes permitidas por minuto.',
                    429,
                    'Espera unos segundos antes de continuar.'
                );
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error(
                    'ROUTE_NOT_FOUND',
                    'server',
                    'El recurso o endpoint solicitado no existe.',
                    404
                );
            }
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error(
                    'METHOD_NOT_ALLOWED',
                    'server',
                    'Método HTTP no permitido para este endpoint.',
                    405
                );
            }
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error(
                    'INTERNAL_SERVER_ERROR',
                    'server',
                    'Ocurrió un error interno controlado en el servidor.',
                    500,
                    'Ningún dato sensible fue expuesto. Revisa los logs internos del servidor.'
                );
            }
        });
    })->create();
