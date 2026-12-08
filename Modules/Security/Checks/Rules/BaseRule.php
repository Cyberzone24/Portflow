<?php

namespace Modules\Security\Checks\Rules;

use Modules\Security\Checks\Rule;

abstract class BaseRule implements Rule
{
    public function version(): int
    {
        return 1;
    }

    public function defaults(): array
    {
        return [];
    }

    /** Liste kurz halten: „Port 3, Port 5 … (+12)“ */
    protected static function list(array $items, int $max = 12): string
    {
        $shown = array_slice($items, 0, $max);

        return implode(', ', $shown).(count($items) > $max ? ' … (+'.(count($items) - $max).')' : '');
    }
}
