<?php
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php')
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo(fn () => url('/').'#staff');
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn ($request, $e) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(function (Illuminate\Database\UniqueConstraintViolationException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'That email, license, or plate is already registered.'], 409);
            }
        });
    })
    ->create();
