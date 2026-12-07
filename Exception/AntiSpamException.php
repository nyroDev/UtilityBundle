<?php

namespace NyroDev\UtilityBundle\Exception;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Thrown by AntiSpamService when a request is identified as spam.
 * Status code and message come from the antispam profile configuration.
 */
class AntiSpamException extends HttpException
{
    public function __construct(
        private readonly string $profile,
        private readonly string $reason,
        int $statusCode,
        string $message = '',
        ?Throwable $previous = null,
        array $headers = [],
    ) {
        parent::__construct($statusCode, $message, $previous, $headers);
    }

    public function getProfile(): string
    {
        return $this->profile;
    }

    /**
     * Internal reason of the rejection (ie: "honeypot", "too fast (1s)"), should not be displayed to the user.
     */
    public function getReason(): string
    {
        return $this->reason;
    }
}
