<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Retrying cannot fix this shipment; a person has to check it.
 */
class ShipmentNeedsReviewException extends RuntimeException {}
