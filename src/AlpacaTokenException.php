<?php

namespace SocialiteAlpaca;

use RuntimeException;
use Throwable;

/**
 * Thrown when Alpaca rejects the access token used to read an account.
 *
 * Alpaca does not issue refresh tokens, so the only recovery is asking the
 * user to link their account again.
 */
class AlpacaTokenException extends RuntimeException
{
    public function __construct(
        string $message,
        protected readonly ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Create an exception for a rejected access token.
     */
    public static function rejected(int $statusCode, ?Throwable $previous = null): self
    {
        return new self(
            "Alpaca rejected the access token (HTTP {$statusCode}). The token is invalid or has expired; the user must link their Alpaca account again.",
            $statusCode,
            $previous,
        );
    }

    /**
     * Get the HTTP status Alpaca responded with, when available.
     */
    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }
}
