<?php

namespace Modules\Cybertools\Services;

use RuntimeException;

class CybertoolsException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** Token ungültig, gesperrt oder ohne Recht → Admin muss handeln */
    public function isAuthProblem(): bool
    {
        return in_array($this->status, [401, 403], true);
    }
}
