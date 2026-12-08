<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Log;
use Throwable;

class SensitiveExceptionReporter
{
    public static function report(
        string $operation,
        Throwable $exception,
        ?int $attemptId = null
    ): void {
        $context = [
            'operation' => $operation,
            'exception_type' => $exception::class,
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine(),
        ];

        if ($attemptId !== null) {
            $context['registration_attempt_id'] = $attemptId;
        }

        Log::error(
            'Sensitive authentication operation failed.',
            $context
        );
    }
}
