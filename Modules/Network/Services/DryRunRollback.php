<?php

namespace Modules\Network\Services;

use RuntimeException;

/** Rollt eine Probe-Erfassung (dry_run) zurück, nachdem der Plan berechnet ist */
class DryRunRollback extends RuntimeException {}
