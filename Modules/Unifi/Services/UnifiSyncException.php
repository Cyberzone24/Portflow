<?php

namespace Modules\Unifi\Services;

use RuntimeException;

/** Abgleich nicht möglich (Site unbekannt, Geräte nicht lesbar) */
class UnifiSyncException extends RuntimeException {}
