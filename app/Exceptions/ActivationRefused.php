<?php

namespace App\Exceptions;

use DomainException;

/**
 * T-442 — a file that may not be given a family activation link, with the
 * reason in Arabic for the issuer to read. The only failure the screen shows
 * as written: anything else is a fault, not a reason, and is not shown.
 */
class ActivationRefused extends DomainException {}
