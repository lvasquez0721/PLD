<?php

namespace App\Exceptions\Sit;

use RuntimeException;

class SitBatchException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $codigo,
        public readonly int $httpStatus = 422,
        public readonly array $meta = []
    ) {
        parent::__construct($message);
    }
}
