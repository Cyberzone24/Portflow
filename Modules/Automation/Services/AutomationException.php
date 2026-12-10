<?php

namespace Modules\Automation\Services;

use RuntimeException;

class AutomationException extends RuntimeException
{
    /** Gerät ist gesperrt, weil schon eine Ausführung läuft (später erneut versuchen) */
    public const LOCKED = 409;
}
