<?php

namespace Tests\Feature\Auth;

use App\Services\Auth\SensitiveExceptionReporter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class SensitiveExceptionReporterTest extends TestCase
{
    public function test_sensitive_exception_reporting_retains_only_safe_diagnostic_context(): void
    {
        $exception = new RuntimeException(
            'Sensitive access token: synthetic-access-token',
            0,
            new RuntimeException(
                'Sensitive refresh token: synthetic-refresh-token'
            )
        );

        Log::shouldReceive('error')
            ->once()
            ->with(
                'Sensitive authentication operation failed.',
                [
                    'operation' => 'registration_request',
                    'exception_type' => RuntimeException::class,
                    'file' => basename($exception->getFile()),
                    'line' => $exception->getLine(),
                ]
            );

        SensitiveExceptionReporter::report(
            'registration_request',
            $exception
        );
    }

    public function test_sensitive_exception_reporting_excludes_database_query_bindings(): void
    {
        $exception = new QueryException(
            'pgsql',
            'select * from registration_attempts where token = ?',
            ['synthetic-reservation-token'],
            new RuntimeException(
                'Database failure containing synthetic-private-data'
            )
        );

        Log::shouldReceive('error')
            ->once()
            ->with(
                'Sensitive authentication operation failed.',
                [
                    'operation' => 'registration_finalisation',
                    'exception_type' => QueryException::class,
                    'file' => basename($exception->getFile()),
                    'line' => $exception->getLine(),
                    'registration_attempt_id' => 42,
                ]
            );

        SensitiveExceptionReporter::report(
            'registration_finalisation',
            $exception,
            42
        );
    }

    public function test_sensitive_exception_reporting_supports_operations_without_a_registration_attempt(): void
    {
        $exception = new RuntimeException(
            'Provisioning failure: synthetic-signature'
        );

        Log::shouldReceive('error')
            ->once()
            ->with(
                'Sensitive authentication operation failed.',
                [
                    'operation' => 'application_enrolment',
                    'exception_type' => RuntimeException::class,
                    'file' => basename($exception->getFile()),
                    'line' => $exception->getLine(),
                ]
            );

        SensitiveExceptionReporter::report(
            'application_enrolment',
            $exception
        );
    }
}
