<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * T-472 — stopping an account or starting it again, refused, with the reason
 * in Arabic for the actor to read. The only failure the accounts list and an
 * alert's stop show as written: a database error is a fault, not a reason,
 * and is not shown.
 */
class AccountSwitchRefused extends RuntimeException {}
