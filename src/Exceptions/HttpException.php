<?php

declare( strict_types = 1 );

namespace Ocolin\Wisdm\Exceptions;

use Exception;
use Throwable;

class HttpException extends Exception
{
    /**
     * @param string $message
     * @param ?string $kind Why a transport failure happened: dns, connect,
     *   timeout, tls, no_reply or unknown. Null for every other HttpException.
     * @param ?Throwable $previous
     */
    public function __construct(
        string $message = '',
        public readonly ?string $kind = null,
        ?Throwable $previous = null,
    )
    {
        parent::__construct( message: $message, previous: $previous );
    }
}