<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Fullscript may or may not have created the order, so it must not be sent again.
 */
class SubmissionUncertainException extends RuntimeException {}
