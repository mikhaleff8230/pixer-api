<?php

namespace App\Services\DigitalProducts;

use RuntimeException;

class DigitalFulfillmentException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message
    ) {
        parent::__construct($message);
    }
}
