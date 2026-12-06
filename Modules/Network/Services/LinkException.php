<?php

namespace Modules\Network\Services;

use RuntimeException;

/** Fachlicher Fehler bei der Erfassung (wird mit Status und Details als JSON ausgegeben) */
class LinkException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
