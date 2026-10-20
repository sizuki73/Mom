<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class NineRouterException extends RuntimeException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?int $status = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Galat dari respons HTTP provider; status dipakai untuk klasifikasi
     * transient vs permanent.
     */
    public static function fromHttpStatus(int $status, string $message): self
    {
        return new self($message, 0, null, $status);
    }
}
