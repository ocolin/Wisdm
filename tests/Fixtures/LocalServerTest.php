<?php

declare( strict_types = 1 );

namespace Ocolin\Wisdm\Tests\Integration;

use Ocolin\Wisdm\Config;
use Ocolin\Wisdm\Response;
use Ocolin\Wisdm\Wisdm;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the real Guzzle stack against a throwaway local server, so the
 * parts a stubbed client can never reach (multipart encoding, the file
 * handle, headers on the wire) are tested without touching WISDM.
 *
 * Needs no .env and no credentials, so unlike the other integration tests
 * it also runs on a fresh clone. macOS/Linux only (uses /dev/null).
 */
class LocalServerTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    public static function setUpBeforeClass() : void
    {
        // Ask the OS for a free port, then release it for the server to use.
        $probe = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
        if( $probe === false ) {
            self::markTestSkipped( "Cannot find a free port: {$errstr}" );
        }
        self::$port = (int)explode( ':', (string)stream_socket_get_name( $probe, false ))[1];
        fclose( $probe );

        $process = proc_open(
            command: [
                PHP_BINARY, '-S', '127.0.0.1:' . self::$port,
                __DIR__ . '/fixtures/echo.php',
            ],
            descriptor_spec: [
                0 => [ 'file', '/dev/null', 'r' ],
                1 => [ 'file', '/dev/null', 'w' ],
                2 => [ 'file', '/dev/null', 'w' ],
            ],
            pipes: $pipes
        );
        if( !is_resource( $process )) {
            self::markTestSkipped( 'Cannot start the PHP built-in server.' );
        }
        self::$server = $process;

        // Wait until the port accepts connections. fsockopen() warns on a
        // refused connection, which is expected while the server starts.
        $deadline = microtime( true ) + 3.0;
        while( microtime( true ) < $deadline )
        {
            $conn = @fsockopen( '127.0.0.1', self::$port, $e, $s, 0.2 );
            if( $conn !== false ) { fclose( $conn ); return; }
            usleep( 50_000 );
        }

        self::tearDownAfterClass();
        self::markTestSkipped( 'The PHP built-in server did not start in time.' );
    }

    public static function tearDownAfterClass() : void
    {
        if( is_resource( self::$server )) {
            proc_terminate( self::$server );
            proc_close( self::$server );
        }
        self::$server = null;
    }

    public function test_upload_sends_file_params_and_api_key() : void
    {
        $tmp = tempnam( sys_get_temp_dir(), 'wisdm_up_' );
        file_put_contents( $tmp, "site,lat\nA,1\n" );

        try {
            $response = $this->wisdm()->upload(
                endpoint: '/networks/import-networks',
                filePath: $tmp,
                params:   [ 'colour' => '#808080', 'site_name_field' => 'Site_Name' ],
            );
        }
        finally { unlink( $tmp ); }

        $this->assertSame( 200, $response->status );
        $this->assertSame( 'POST', $response->body->method );
        $this->assertSame( '/networks/import-networks', $response->body->uri );
        $this->assertSame( 'test-token', $response->body->api_key );

        // The file arrives in a field named "file", with its own name and bytes.
        $this->assertSame( basename( $tmp ), $response->body->files->file->name );
        $this->assertSame( "site,lat\nA,1\n", $response->body->files->file->content );

        $this->assertSame( '#808080', $response->body->post->colour );
        $this->assertSame( 'Site_Name', $response->body->post->site_name_field );
    }

    public function test_upload_without_params_sends_only_the_file() : void
    {
        $tmp = tempnam( sys_get_temp_dir(), 'wisdm_up_' );
        file_put_contents( $tmp, 'logo-bytes' );

        try {
            $response = $this->wisdm()->upload(
                endpoint: '/accounts/logo',
                filePath: $tmp,
            );
        }
        finally { unlink( $tmp ); }

        $this->assertSame( 'logo-bytes', $response->body->files->file->content );
        $this->assertEmpty( (array)$response->body->post );
    }

    public function test_get_interpolates_path_and_sends_remaining_query() : void
    {
        $response = $this->wisdm()->get(
            endpoint: '/antennas/{id}',
            query:    [ 'id' => 5, 'page' => 2 ],
        );

        $this->assertSame( '/antennas/5?page=2', $response->body->uri );
        $this->assertSame( 'test-token', $response->body->api_key );
    }

    public function test_get_many_returns_each_result_under_its_key() : void
    {
        $out = $this->wisdm()->getMany([
            'a' => [ 'endpoint' => '/antennas/{id}', 'query' => [ 'id' => 1 ]],
            'b' => [ 'endpoint' => '/sites/{id}',    'query' => [ 'id' => 2 ]],
        ]);

        $this->assertInstanceOf( Response::class, $out['a'] );
        $this->assertInstanceOf( Response::class, $out['b'] );
        $this->assertSame( '/antennas/1', $out['a']->body->uri );
        $this->assertSame( '/sites/2',    $out['b']->body->uri );
    }

    private function wisdm() : Wisdm
    {
        return new Wisdm( config: new Config(
            host:  'http://127.0.0.1:' . self::$port,
            token: 'test-token',
        ));
    }
}