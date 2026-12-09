<?php

namespace App\Exceptions;

use RuntimeException;

class PasswordRecoveryException extends RuntimeException
{
    public const INVALID_CODE = 'invalid_code';

    public const SAME_PASSWORD = 'same_password';

    public const WEAK_PASSWORD = 'weak_password';

    public const SESSION_EXPIRED = 'session_expired';

    public const RATE_LIMITED = 'rate_limited';

    public const UNAVAILABLE = 'unavailable';

    public const UNEXPECTED = 'unexpected';

    public function __construct(
        public readonly string $reason
    ) {
        parent::__construct(
            'password_recovery_'.$reason
        );
    }
}
