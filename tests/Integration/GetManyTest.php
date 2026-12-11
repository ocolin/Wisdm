<?php

declare( strict_types = 1 );

namespace Ocolin\Wisdm\Tests\Integration;

use GuzzleHttp\Exception\GuzzleException;
use Ocolin\EasyEnv\Env as EasyEnv;
use Ocolin\Wisdm\Config;
use Ocolin\Wisdm\Exceptions\HttpException;
use Ocolin\Wisdm\Response;
use Ocolin\Wisdm\Wisdm;
use PHPUnit\Framework\TestCase;

class GetManyTest extends TestCase
{
    public static function setUpBeforeClass() : void
    {
        // Overwrites the fake .env.example values the bootstrap loaded.
        EasyEnv::load( files: __DIR__ . '/../../.env' );
    }

    public function test_get_many_returns_each_result_under_its_key() : void
    {
        $wisdm = new Wisdm();

        $out = $wisdm->getMany([
            'first'  => [ 'endpoint' => '/antennas/{id}', 'query' => [ 'id' => 99999 ]],
            'second' => [ 'endpoint' => '/antennas/{id}', 'query' => [ 'id' => 99998 ]],
        ]);

        $this->assertSame( ['first', 'second'], array_keys( $out ));

        foreach( $out as $outcome )
        {
            $this->assertInstanceOf( Response::class, $outcome );
            $this->assertSame( 404, $outcome->status );
            $this->assertSame( 'not_found', $outcome->body->error );
        }
    }

    public function test_get_many_transport_failure_hides_the_original_by_default() : void
    {
        $wisdm = new Wisdm( config: $this->deadHostConfig( includePrevious: false ));

        $out = $wisdm->getMany([ 'a' => [ 'endpoint' => '/antennas/1' ]]);

        $this->assertInstanceOf( HttpException::class, $out['a'] );
        $this->assertNull( $out['a']->getPrevious() );
        $this->assertStringNotContainsString( '127.0.0.1', $out['a']->getMessage() );

        // Real Guzzle, real refused connection. This is the check that
        // failureKind() still understands the message Guzzle produces, since
        // the unit tests build their own messages and could not notice a
        // format change.
        $this->assertContains( $out['a']->kind, [ 'connect', 'timeout' ] );
    }

    public function test_get_many_transport_failure_chains_original_when_enabled() : void
    {
        $wisdm = new Wisdm( config: $this->deadHostConfig( includePrevious: true ));

        $out = $wisdm->getMany([ 'a' => [ 'endpoint' => '/antennas/1' ]]);

        $this->assertInstanceOf( HttpException::class, $out['a'] );
        $this->assertInstanceOf( GuzzleException::class, $out['a']->getPrevious() );
    }

    /**
     * Port 9 on loopback is normally closed, so the connection is refused
     * immediately, which is a real Guzzle failure with no external traffic.
     */
    private function deadHostConfig( bool $includePrevious ) : Config
    {
        return new Config(
            host:            'http://127.0.0.1:9',
            token:           'not-a-real-token',
            options:         [ 'timeout' => 2, 'connect_timeout' => 2 ],
            includePrevious: $includePrevious
        );
    }
}