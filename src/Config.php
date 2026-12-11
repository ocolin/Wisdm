<?php

declare( strict_types = 1 );

namespace Ocolin\Wisdm;

use Ocolin\GlobalType\ENV;
use Ocolin\Wisdm\Exceptions\ConfigException;

readonly class Config
{
    /**
     * @var string Host of WISDM API server.
     */
    public string $host;

    /**
     * @var string API authentication token.
     */
    public string $token;

    /**
     * @var array<string, mixed> Guzzle optional parameters.
     */
    public array $options;

    /**
     * @var bool Whether a failed request keeps the original Guzzle exception
     *   as the previous exception of the HttpException.
     */
    public bool $includePrevious;

    /**
     * @param string|null $host
     * @param string|null $token
     * @param array<string, mixed> $options
     * @param bool $includePrevious Attach the original Guzzle exception to the
     *  HttpException of any failed request. Off by default because that
     *  exception's message holds the full request URL, including customer
     *  coordinates, and it holds the request object, whose headers include
     *  the API token. Anything that logs, dumps or serializes the exception
     *  chain can write both out. Turn it on only for a client whose
     *  exceptions stay somewhere trusted. Deliberately not read from the
     *  environment, so it can only change in the code that builds the client.
 * @throws ConfigException
     */
    public function __construct(
        ?string $host            = null,
        ?string $token           = null,
        array $options         = [],
        bool $includePrevious = false
    )
    {
        $this->host = $host ?? ENV::getStringNull( name: 'WISDM_API_HOST' )
            ?? throw new ConfigException( message: 'Hostname is not set.' );

        $this->token = $token ?? ENV::getStringNull( name: 'WISDM_API_TOKEN' )
            ?? throw new ConfigException( message: 'Token is not set.' );

        // Callers may not set headers: the auth header is applied once in the
        // HTTP constructor, and a caller-supplied array would replace it.
        unset( $options['headers'] );

        // connect_timeout is separate from timeout on purpose. timeout limits
        // the whole request, so without a connect limit an unreachable host
        // can hold a request for all 20 seconds, and getMany() takes about as
        // long as its slowest request. 5 seconds is generous for a healthy
        // link and still fails fast. Callers can raise or lower it, and 0
        // restores Guzzle's wait-indefinitely behavior.
        $this->options = array_merge(
            [ 'timeout' => 20, 'connect_timeout' => 5, 'verify' => true ],
            $options
        );

        $this->includePrevious = $includePrevious;
    }
}