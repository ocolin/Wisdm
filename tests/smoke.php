<?php

declare( strict_types = 1 );

/**
 * Live smoke test for the WISDM client: a few real, read-only calls against
 * the real API, run by hand or from cron to answer one question: does the
 * whole path still work (token accepted, host reachable, JSON decoded, error
 * shape unchanged)?
 *
 * Deliberately not a PHPUnit test. PHPUnit proves the code is right against
 * stubs and a local server; this proves the code, the token and WISDM still
 * agree, and WISDM can change without anything in the repository changing.
 *
 * Needs a real .env, plus WISDM_SMOKE_ANTENNA_ID set to the id of an antenna
 * that exists in the account (the "known id" check reads it).
 *
 * Usage:
 *   php tests/smoke.php            one line per check
 *   php tests/smoke.php --quiet    prints only failures, so cron stays silent
 *                                  while everything is healthy
 * Exit code: 0 all passed, 1 a check failed, 2 could not start.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Ocolin\EasyEnv\Env as EasyEnv;
use Ocolin\Wisdm\Config;
use Ocolin\Wisdm\Exceptions\HttpException;
use Ocolin\Wisdm\Response;
use Ocolin\Wisdm\Wisdm;

$quiet = in_array( '--quiet', $argv, true );

try {
    EasyEnv::load( files: __DIR__ . '/../.env' );
    $wisdm = new Wisdm( config: new Config(
        options: [ 'connect_timeout' => 3 ]
    ));
}
catch( Throwable $e ) {
    fwrite( STDERR, 'Cannot start: ' . $e->getMessage() . PHP_EOL );
    exit( 2 );
}

$antennaId = getenv( 'WISDM_SMOKE_ANTENNA_ID' );
if( $antennaId === false ) { $antennaId = $_ENV['WISDM_SMOKE_ANTENNA_ID'] ?? false; }
if( !is_string( $antennaId ) || !ctype_digit( $antennaId )) {
    fwrite( STDERR,
        'Cannot start: set WISDM_SMOKE_ANTENNA_ID in .env to the id of an '
        . 'antenna that exists.' . PHP_EOL
    );
    exit( 2 );
}

// Each check: the request, the status it must return, and a closure that
// looks at the decoded body. The closure is the part that differs per check,
// so it is passed in instead of writing a separate branch for each one.
$checks = [
    'unknown-id-is-404' => [
        'endpoint' => '/antennas/{id}',
        'query'    => [ 'id' => 99999 ],
        'status'   => 404,
        'valid'    => fn( mixed $body ) : bool =>
            is_object( $body ) && ( $body->error ?? null ) === 'not_found',
    ],
    'known-id-is-200' => [
        'endpoint' => '/antennas/{id}',
        'query'    => [ 'id' => (int)$antennaId ],
        'status'   => 200,
        'valid'    => fn( mixed $body ) : bool => is_object( $body ),
    ],
];

/**
 * Returns null when the result is what the check expects, otherwise a short
 * reason. Only strings this client built are printed: failure messages name
 * the failure type and never a URL, token or coordinates.
 */
function judge(
    Response|HttpException $result,
    int $status,
    \Closure $valid
) : ?string
{
    if( $result instanceof HttpException ) {
        return 'no reply: ' . $result->getMessage();
    }
    if( $result->status !== $status ) {
        return "expected {$status}, got {$result->status}";
    }
    return $valid( $result->body ) ? null : 'unexpected reply body';
}

// A closure that updates $failures from outside its own scope. The & after
// use is what lets it change the caller's variable instead of a copy.
$failures = 0;
$report   = function(
    string $mode, string $name, ?string $problem, float $seconds
) use ( &$failures, $quiet ) : void
{
    if( $problem !== null ) { $failures++; }
    if( $quiet && $problem === null ) { return; }

    printf(
        "%s %-5s %-20s %5.2fs%s\n",
        $problem === null ? 'PASS' : 'FAIL',
        $mode,
        $name,
        $seconds,
        $problem === null ? '' : "  {$problem}"
    );
};

// One request at a time, through get().
foreach( $checks as $name => $check )
{
    $start = microtime( true );
    try {
        $result = $wisdm->get(
            endpoint: $check['endpoint'], query: $check['query']
        );
    }
    catch( HttpException $e ) { $result = $e; }

    $report(
        'get', $name,
        judge( $result, $check['status'], $check['valid'] ),
        microtime( true ) - $start
    );
}

// All of them at once, through getMany(). The time shown is for the whole
// batch, since the requests overlap.
$requests = array_map(
    fn( array $check ) : array => [
        'endpoint' => $check['endpoint'],
        'query'    => $check['query'],
    ],
    $checks
);

$start   = microtime( true );
$results = $wisdm->getMany( $requests );
$elapsed = microtime( true ) - $start;

foreach( $checks as $name => $check )
{
    $report(
        'many', $name,
        judge( $results[ $name ], $check['status'], $check['valid'] ),
        $elapsed
    );
}

exit( $failures === 0 ? 0 : 1 );