<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * T-473 — a delegation the rules refuse, with the reason in Arabic for the
 * chairman to read. The only failure the screen shows as written: a database
 * error is a fault, not a reason, and is not shown.
 */
class DelegationRefused extends RuntimeException {}
