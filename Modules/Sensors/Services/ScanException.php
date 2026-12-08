<?php

namespace Modules\Sensors\Services;

/** Auftrag nicht zulässig (fehlendes Vertragsmerkmal, Ziel außerhalb des Kunden, kein Sensor …) */
class ScanException extends \RuntimeException {}
