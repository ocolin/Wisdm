<?php

declare( strict_types = 1 );

namespace Ocolin\Wisdm;

use Throwable;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use InvalidArgumentException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Exception\GuzzleException;
use Ocolin\Wisdm\Exceptions\HttpException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;


class HTTP
{
    /**
     * @var ClientInterface Guzzle client.
     */
    private ClientInterface $client;

    /**
     * List of valid HTTP methods for this API.
     */
    private const array VALID_METHODS = [
        'GET',
        'POST',
        'PATCH',
        'DELETE',
    ];


/* CONSTRUCTOR
----------------------------------------------------------------------------- */

    /**
     * @param Config $config Configuration data object.
     * @param ?ClientInterface $client Guzzle client for mocking.
     */
    public function __construct(
        readonly private Config $config,
        ?ClientInterface $client = null
    )
    {
        // $config->options is a caller-supplied pass-through (see Config), so
        // PHPStan cannot prove it fits Guzzle 8's typed option shape. Guzzle
        // validates the values itself when the client is built. The matching
        // ignore is in phpstan.neon, not inline, because it only applies when
        // Guzzle 8 is installed.
        $this->client = $client ?? new Client(
            array_merge(
                $this->config->options,
                [
                    'base_uri' => rtrim(
                            string: $this->config->host, characters: '/'
                        ) . '/',
                    'http_errors' => false,
                    'headers'    => [
                        'X-API-Key' => $this->config->token,
                        'User-Agent' => 'Ocolin Client 3.0'
                    ],

                ]
            )
        );
    }



/* MAKE HTTP REQUEST
----------------------------------------------------------------------------- */

    /**
     * @param string $path URI endpoint path.
     * @param string $method HTTP method.
     * @param array<string, string|int|float|bool> $query HTTP query and path parameters.
     * @param array<string, mixed> $body HTTP POST body parameters.
     * @return Response Client response object.
     * @throws HttpException
     */
    public function request(
        string $path,
        string $method = 'GET',
        array $query = [],
        array $body = [],
    ) : Response
    {
        $method = strtoupper( string: $method );
        if( !in_array(
            needle: $method, haystack: self::VALID_METHODS, strict: true )
        ) {
            throw new HttpException(  message: "Invalid HTTP method: {$method}" );
        }

        $path = self::buildPath( path: $path, query: $query );

        $options = [];
        if( !empty( $query )) { $options['query'] = $query; }
        if( !empty( $body ))  { $options['json']  = $body;  }

        return self::buildResponse(
            response: $this->send(
                method: $method,
                uri: $path,
                options: $options,
            )
        );
    }



/* MAKE SEVERAL GET REQUESTS AT ONCE
----------------------------------------------------------------------------- */

    /**
     * Send several GET requests concurrently and report the outcome of each.
     *
     * Why this exists: a caller that needs many independent answers would
     * otherwise wait for the sum of the calls. requestAsync() queues each
     * request on Guzzle's shared cURL multi handle and settle()->wait() drives
     * them together, so the total time is about that of the slowest request.
     *
     * Why it never throws for one request: a failed request must not hide the
     * answers of the others. Every input key comes back holding either a
     * Response or an HttpException, in the same order as the input.
     *
     * Two kinds of failure: an HttpException means the request never produced
     * a usable reply (connection error, timeout, undecodable JSON). A Response
     * can still carry a 404 or 500, so callers must check both.
     *
     * Why failure messages are written by hand: Guzzle's own messages include
     * the full request URL, which carries customer coordinates, and exception
     * messages end up in alert emails and logs. The original exception is only
     * chained when Config::$includePrevious is on, because its message holds
     * that URL.
     *
     * Timeouts: each request keeps the client's own limits, so the whole call
     * takes about one timeout at most. There is no cap on how many run at once,
     * so this is meant for a handful of requests, not hundreds.
     *
     * @param array<string|int, array{
     *     endpoint: string,
     *     query?: array<string, string|int|float|bool>
     * }> $requests
     * @return array<string|int, Response|HttpException> Same keys and order.
     */
    public function getMany( array $requests ) : array
    {
        $promises = [];

        foreach( $requests as $key => $request )
        {
            $query = $request['query'] ?? [];
            $path  = self::buildPath( path: $request['endpoint'], query: $query );

            $options = [];
            if( !empty( $query )) { $options['query'] = $query; }

            // requestAsync() can throw before a promise exists (for example a
            // URI Guzzle cannot parse). Turning that into a rejected promise
            // sends it down the same path as a network failure.
            try {
                $promises[ $key ] = $this->client->requestAsync(
                    method: 'GET',
                    uri: $path,
                    options: $options,
                );
            }
            catch( InvalidArgumentException | GuzzleException $e ) {
                $promises[ $key ] = Create::rejectionFor( $e );
            }
        }

        /** @var array<string|int, array{state: string, value?: mixed, reason?: mixed}> $settled */
        $settled = Utils::settle( $promises )->wait();

        // Walk the caller's own keys, not $settled, so output order never
        // depends on how settle() orders its results.
        $outcomes = [];
        foreach( array_keys( $requests ) as $key )
        {
            $result = $settled[ $key ];

            $outcomes[ $key ] = $result['state'] === PromiseInterface::FULFILLED
                ? self::tryBuildResponse( response: $result['value'] ?? null )
                : self::buildFailure(
                    reason:          $result['reason'] ?? null,
                    includePrevious: $this->config->includePrevious
                );
        }

        return $outcomes;
    }



/* UPLOAD CONTENTS TO API
----------------------------------------------------------------------------- */

    /**
     * @param string $path URI endpoint path.
     * @param string $filePath Path to upload file.
     * @param array<string, mixed> $params POST body parameters.
     * @return Response Client response object.
     * @throws HttpException
     */
    public function upload(
        string $path,
        string $filePath,
        array $params = []
    ): Response
    {
        // Checked before fopen() because fopen() reports a missing file as a
        // PHP warning as well as returning false.
        if( !is_file( $filePath ) || !is_readable( $filePath )) {
            throw new HttpException( message: "Cannot open file: {$filePath}" );
        }

        $resource = fopen( filename: $filePath, mode: 'r' );
        if( $resource === false ) {
            throw new HttpException( message: "Cannot open file: {$filePath}" );
        }

        // finally, not a plain fclose() after the request: a bad param or a
        // failed send throws before the line after the request would run, and
        // Guzzle may already have closed the stream it wrapped, so the close
        // is guarded.
        try
        {
            $multi = [[
                'name'     => 'file',
                'contents' => $resource,
                'filename' => basename( path: $filePath )
            ]];

            foreach( $params as $name => $value )
            {
                if( !is_scalar( $value )) {
                    throw new HttpException(
                        message: "Invalid param value: {$name}"
                    );
                }
                $multi[] = [ 'name' => $name, 'contents' => (string)$value ];
            }

            return self::buildResponse( $this->send(
                 method: 'POST',
                    uri: $path,
                options: [ 'multipart' => $multi ]
            ));
        }
        finally
        {
            if( is_resource( $resource )) { fclose( $resource ); }
        }
    }



/* SEND ONE REQUEST, REPORTING TRANSPORT FAILURES SAFELY
----------------------------------------------------------------------------- */

    /**
     * Every single request goes through here so transport failures (timeouts,
     * refused connections) are reported the same safe way by every method.
     * Guzzle's own message contains the full request URL, and the exception
     * holds the request object, whose headers include X-API-Key. Neither is
     * exposed unless Config::$includePrevious is on.
     *
     * HTTP error statuses never reach the catch, because http_errors is off:
     * a 404 or 500 comes back as an ordinary reply.
     *
     * @param array<string, mixed> $options
     * @throws HttpException
     */
    private function send(
        string $method,
        string $uri,
        array $options
    ) : ResponseInterface
    {
        try {
            return $this->client->request(
                 method: $method,
                    uri: $uri,
                options: $options,
            );
        }
        catch( GuzzleException $e ) {
            throw self::buildFailure(
                reason:          $e,
                includePrevious: $this->config->includePrevious
            );
        }
    }



/* BUILD URI PATH
----------------------------------------------------------------------------- */

    /**
     * Replaces any variable tokens in URI path and replaces with values.
     *
     * @param string $path HTTP URI path.
     * @param array<string, string|int|float|bool> $query HTTP query and path
     *  parameters.
     * @return string Interpolated URI path.
     */
    private static function buildPath( string $path, array &$query ): string
    {
        $path = ltrim( string: $path, characters: '/' );
        if( !str_contains( haystack: $path, needle: '{' )) { return $path; }

        foreach( $query as $key => $value )
        {
            if( str_contains( haystack: $path, needle: "{{$key}}" )) {
                $path = str_replace(
                    search: "{{$key}}", replace: (string)$value, subject: $path
                );
                unset( $query[$key] );
            }
        }

        return $path;
    }



/* BUILD HTTP RESPONSE OBJECT
----------------------------------------------------------------------------- */

    /**
     * @param ResponseInterface $response Guzzle PSR Response object.
     * @return Response API client response object.
     * @throws HttpException
     */
    private static function buildResponse( ResponseInterface $response ): Response
    {
        $contentType = $response->getHeaderLine( 'Content-Type' );
        $raw         = $response->getBody()->getContents();

        if( str_contains( haystack: $contentType, needle: 'application/json' ))
        {
            // An empty body is legitimate (a 204 from a DELETE, for example)
            // even when the server still labels it JSON, and json_decode()
            // reports an empty string as a syntax error. Empty means "no
            // content", which is null, not a decode failure.
            if( trim( $raw ) === '' ) { $body = null; }
            else
            {
                $body = json_decode( json: $raw );

                if( json_last_error() !== JSON_ERROR_NONE ) {
                    throw new HttpException(
                        message: 'Failed to decode JSON response: '
                        . json_last_error_msg()
                    );
                }
            }
        }
        else { $body = $raw; }

        return new Response(
            status:        $response->getStatusCode(),
            statusMessage: $response->getReasonPhrase(),
            headers:       $response->getHeaders(),
            contentType:   $contentType,
            body:          $body,
        );
    }



/* TURN A SETTLED REPLY INTO A RESPONSE OR AN EXCEPTION
----------------------------------------------------------------------------- */

    /**
     * @param mixed $response Value a fulfilled promise produced.
     * @return Response|HttpException Never throws, so one bad body cannot end
     *   the batch.
     */
    private static function tryBuildResponse( mixed $response ) : Response|HttpException
    {
        if( !$response instanceof ResponseInterface ) {
            return new HttpException(
                message: 'HTTP client returned an unexpected result.'
            );
        }

        try { return self::buildResponse( response: $response ); }
        catch( HttpException $e ) { return $e; }
    }



/* TURN A REJECTED PROMISE INTO AN EXCEPTION
----------------------------------------------------------------------------- */

    /**
     * Static and given a plain bool, not the Config, so a test can call it
     * with either setting without building a client.
     *
     * @param mixed $reason Why the promise was rejected, normally a Guzzle
     *   exception.
     * @param bool $includePrevious Chain the original exception. Its message
     *   holds the full request URL, and the request's headers, including X-API-Keym
     *   so this stays off unless Config allows it.
     * @return HttpException Message names only the failure type, never the URL.
     */
    private static function buildFailure(
        mixed $reason,
        bool $includePrevious
    ) : HttpException
    {
        $original = $reason instanceof Throwable ? $reason : null;
        $class    = $original !== null ? $original::class : 'unknown';
        $kind     = self::failureKind( original: $original );

        // Only the fixed words from failureKind() are added to the message,
        // never text from cURL, because cURL's own text can carry the host.
        $detail = $kind === 'unknown' ? '' : ", {$kind}";

        return new HttpException(
            message: "HTTP request failed ({$class}{$detail}).",
            kind: $kind,
            previous: $includePrevious ? $original : null,
        );
    }

    /**
     * Names why a request failed using only the cURL error number. A timeout,
     * a refused connection and a DNS failure are all a ConnectException, so
     * the class name alone cannot tell them apart in a log or an alert.
     *
     * The number is read from the start of Guzzle's message ("cURL error 7:
     * ..."). Guzzle 7 also offered it through getHandlerContext(), but
     * Guzzle 8.7 removed that method, and the message format is the one
     * thing both versions share. Only the digits are taken. The rest of the
     * message ends with the full request URL, so it is never copied anywhere.
     * If a handler other than cURL is in use, or Guzzle changes the format,
     * the result is 'unknown', never an error.
     *
     * Codes are libcurl's CURLE_* values as literals: 6 host not resolved,
     * 7 could not connect, 28 timed out, 35/51/58/59/60 TLS problems, 52
     * empty reply.
     */
    private static function failureKind( ?Throwable $original ) : string
    {
        if( $original === null ) { return 'unknown'; }

        $matched = preg_match(
            '/^cURL error (\d+)/', $original->getMessage(), $found
        );
        if( $matched !== 1 ) { return 'unknown'; }

        return match( (int)$found[1] ) {
            6                  => 'dns',
            7                  => 'connect',
            28                 => 'timeout',
            35, 51, 58, 59, 60 => 'tls',
            52                 => 'no_reply',
            default            => 'unknown',
        };
    }
}