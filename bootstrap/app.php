<?php

use Aws\Exception\AwsException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware()->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (AwsException $e): bool {
            Log::error('S3', ['operation' => $e->getCommand()->getName(), 'code' => $e->getAwsErrorCode(), 'request_id' => $e->getAwsRequestId()]);

            return false;
        });
        $exceptions->render(function (AwsException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Ошибка обращения к S3. Попробуйте продолжить загрузку позже.'], 503);
            }
        });
    })->create();
