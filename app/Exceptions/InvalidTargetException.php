<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A user-facing validation failure for a target hostname or port.
 */
class InvalidTargetException extends RuntimeException {}
