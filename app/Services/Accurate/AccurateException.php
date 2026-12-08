<?php

namespace App\Services\Accurate;

use RuntimeException;

class AccurateException extends RuntimeException
{
    /**
     * @param  bool  $retryable  false = data/mapping problem; retrying the same payload will not help.
     */
    public function __construct(string $message, private readonly bool $retryable = true, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function mapping(string $message): self
    {
        return new self($message, false);
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
