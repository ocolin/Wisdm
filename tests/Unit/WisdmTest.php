<?php

declare( strict_types = 1 );

namespace Ocolin\Wisdm\Tests\Unit;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Ocolin\Wisdm\Config;
use Ocolin\Wisdm\Exceptions\ConfigException;
use Ocolin\Wisdm\Exceptions\HttpException;
use Ocolin\Wisdm\HTTP;
use Ocolin\Wisdm\Response;
use Ocolin\Wisdm\Wisdm;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;


class WisdmTest extends TestCase
{

    /* CONFIG TESTS
    ----------------------------------------------------------------------------- */

    public function test_config_uses_constructor_host() : void
    {
        $config = new Config( host: 'https://custom.host.com', token: 'abc' );
        $this->assertSame( 'https://custom.host.com', $config->host );
    }

    public function test_config_uses_constructor_token() : void
    {
        $config = new Config( host: 'https://custom.host.com', token: 'mytoken' );
        $this->assertSame( 'mytoken', $config->token );
    }

    public function test_config_falls_back_to_env_host() : void
    {
        $config = new Config( token: 'abc' );
        $this->assertSame( getenv( 'WISDM_API_HOST' ), $config->host );
    }

    public function test_config_falls_back_to_env_token() : void
    {
        $config = new Config( host: 'https://custom.host.com' );
        $this->assertSame( getenv( 'WISDM_API_TOKEN' ), $config->token );
    }

    public function test_config_throws_when_host_missing() : void
    {
        $this->withoutEnv( 'WISDM_API_HOST', function() {
            $this->expectException( ConfigException::class );
            $this->expectExceptionMessage( 'Hostname is not set.' );
            new Config( host: null, token: 'abc' );
        });
    }

    public function test_config_throws_when_token_missing() : void
    {
        $this->withoutEnv( 'WISDM_API_TOKEN', function() {
            $this->expectException( ConfigException::class );
            $this->expectExceptionMessage( 'Token is not set.' );
            new Config( host: 'https://custom.host.com', token: null );
        });
    }

    public function test_config_sets_default_timeout() : void
    {
        $config = new Config( host: 'https://custom.host.com', token: 'abc' );
        $this->assertSame( 20, $config->options['timeout'] );
    }

    public function test_config_sets_default_verify() : void
    {
        $config = new Config( host: 'https://custom.host.com', token: 'abc' );
        $this->assertTrue( $config->options['verify'] );
    }

    public function test_config_caller_options_override_defaults() : void
    {
        $config = new Config(
            host: 'https://custom.host.com',
            token: 'abc',
            options: [ 'timeout' => 60 ]
        );
        $this->assertSame( 60, $config->options['timeout'] );
    }

    public function test_config_strips_headers_from_options() : void
    {
        $config = new Config(
            host: 'https://custom.host.com',
            token: 'abc',
            options: [ 'headers' => [ 'X-Custom' => 'value' ] ]
        );
        $this->assertArrayNotHasKey( 'headers', $config->options );
    }

    public function test_config_include_previous_defaults_to_false() : void
    {
        $config = new Config( host: 'https://custom.host.com', token: 'abc' );
        $this->assertFalse( $config->includePrevious );
    }

    public function test_config_include_previous_honors_constructor() : void
    {
        $config = new Config(
            host: 'https://custom.host.com',
            token: 'abc',
            includePrevious: true
        );
        $this->assertTrue( $config->includePrevious );
    }


    /* RESPONSE TESTS
    ----------------------------------------------------------------------------- */

    public function test_response_holds_status_code() : void
    {
        $response = new Response(
            status:        200,
            statusMessage: 'OK',
            headers:       [],
            contentType:   'application/json',
            body:          null
        );
        $this->assertSame( 200, $response->status );
    }

    public function test_response_holds_content_type() : void
    {
        $response = new Response(
            status:        200,
            statusMessage: 'OK',
            headers:       [],
            contentType:   'text/csv',
            body:          'col1,col2'
        );
        $this->assertSame( 'text/csv', $response->contentType );
    }

    public function test_response_holds_raw_body_for_non_json() : void
    {
        $response = new Response(
            status:        200,
            statusMessage: 'OK',
            headers:       [],
            contentType:   'text/csv',
            body:          'col1,col2'
        );
        $this->assertSame( 'col1,col2', $response->body );
    }


    /* HTTP REQUEST TESTS
    ----------------------------------------------------------------------------- */

    public function test_request_throws_on_invalid_method() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockClient() );

        $this->expectException( HttpException::class );
        $this->expectExceptionMessage( 'Invalid HTTP method: PUT' );
        $http->request( path: '/test', method: 'PUT' );
    }

    public function test_request_returns_response_object() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockJsonClient() );

        $response = $http->request( path: '/test' );
        $this->assertInstanceOf( Response::class, $response );
    }

    public function test_request_decodes_json_response() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockJsonClient(
            body: '{"id":1,"name":"test"}'
        ));

        $response = $http->request( path: '/test' );
        $this->assertInstanceOf( \stdClass::class, $response->body );
        $this->assertSame( 1, $response->body->id );
    }

    public function test_request_returns_raw_body_for_csv_response() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockClient(
            contentType: 'text/csv',
            body:        'col1,col2\nval1,val2'
        ));

        $response = $http->request( path: '/test' );
        $this->assertIsString( $response->body );
    }

    public function test_request_returns_raw_body_for_binary_response() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockClient(
            contentType: 'image/png',
            body:        'fakebinarydata'
        ));

        $response = $http->request( path: '/test' );
        $this->assertIsString( $response->body );
        $this->assertSame( 'image/png', $response->contentType );
    }

    public function test_request_substitutes_path_tokens() : void
    {
        $captured = [];
        $mock     = $this->createMock( ClientInterface::class );
        $mock->expects( $this->once() )
            ->method( 'request' )
            ->willReturnCallback( function( $method, $uri, $options ) use ( &$captured ) {
                $captured['uri'] = $uri;
                return new GuzzleResponse( 200, ['Content-Type' => 'application/json'], '{}' );
            });

        $config   = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http     = new HTTP( config: $config, client: $mock );
        $http->request( path: '/antennas/{id}', query: ['id' => 42] );

        $this->assertSame( 'antennas/42', $captured['uri'] );
    }

    public function test_request_removes_path_tokens_from_query_string() : void
    {
        $captured = [];
        $mock     = $this->createMock( ClientInterface::class );
        $mock->expects( $this->once() )
            ->method( 'request' )
            ->willReturnCallback( function( $method, $uri, $options ) use ( &$captured ) {
                $captured['options'] = $options;
                return new GuzzleResponse( 200, ['Content-Type' => 'application/json'], '{}' );
            });

        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $mock );
        $http->request( path: '/antennas/{id}', query: ['id' => 42] );

        $this->assertArrayNotHasKey( 'query', $captured['options'] );
    }

    public function test_request_sends_json_body() : void
    {
        $captured = [];
        $mock     = $this->createMock( ClientInterface::class );
        $mock->expects( $this->once() )
            ->method( 'request' )
            ->willReturnCallback( function( $method, $uri, $options ) use ( &$captured ) {
                $captured['options'] = $options;
                return new GuzzleResponse( 200, ['Content-Type' => 'application/json'], '{}' );
            });

        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $mock );
        $http->request( path: '/networks', method: 'POST', body: ['name' => 'test'] );

        $this->assertArrayHasKey( 'json', $captured['options'] );
        $this->assertSame( ['name' => 'test'], $captured['options']['json'] );
    }

    public function test_request_handles_error_response_as_json() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockJsonClient(
            status: 404,
            body:   '{"error":"not_found"}'
        ));

        $response = $http->request( path: '/antennas/99999' );
        $this->assertSame( 404, $response->status );
        $this->assertSame( 'not_found', $response->body->error );
    }

    public function test_request_throws_on_invalid_json_response() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockJsonClient(
            body: 'not valid json {'
        ));

        $this->expectException( HttpException::class );
        $this->expectExceptionMessage( 'Failed to decode JSON response' );
        $http->request( path: '/test' );
    }


    /* GET MANY TESTS
    ----------------------------------------------------------------------------- */

    public function test_get_many_returns_response_for_each_key() : void
    {
        $http = $this->asyncHttp([
            'a' => Create::promiseFor( $this->jsonReply( '{"id":1}' )),
            'b' => Create::promiseFor( $this->jsonReply( '{"id":2}' )),
        ]);

        $out = $http->getMany([
            'a' => [ 'endpoint' => 'a' ],
            'b' => [ 'endpoint' => 'b' ],
        ]);

        $this->assertSame( 1, $this->asResponse( $out['a'] )->body->id );
        $this->assertSame( 2, $this->asResponse( $out['b'] )->body->id );
    }

    public function test_get_many_keeps_string_and_int_keys_in_input_order() : void
    {
        $http = $this->asyncHttp([
            'x' => Create::promiseFor( $this->jsonReply() ),
            '7' => Create::promiseFor( $this->jsonReply() ),
            'a' => Create::promiseFor( $this->jsonReply() ),
        ]);

        $out = $http->getMany([
            'x' => [ 'endpoint' => 'x' ],
            7   => [ 'endpoint' => '7' ],
            'a' => [ 'endpoint' => 'a' ],
        ]);

        $this->assertSame( ['x', 7, 'a'], array_keys( $out ));
    }

    public function test_get_many_one_failure_does_not_hide_the_others() : void
    {
        $http = $this->asyncHttp([
            'ok'  => Create::promiseFor( $this->jsonReply( '{"id":1}' )),
            'bad' => Create::rejectionFor( $this->connectError() ),
        ]);

        $out = $http->getMany([
            'ok'  => [ 'endpoint' => 'ok' ],
            'bad' => [ 'endpoint' => 'bad' ],
        ]);

        $this->assertInstanceOf( Response::class, $out['ok'] );
        $this->assertInstanceOf( HttpException::class, $out['bad'] );
    }

    public function test_get_many_bad_json_fails_only_that_key() : void
    {
        $http = $this->asyncHttp([
            'ok'  => Create::promiseFor( $this->jsonReply( '{"id":1}' )),
            'bad' => Create::promiseFor( $this->jsonReply( 'not json {' )),
        ]);

        $out = $http->getMany([
            'ok'  => [ 'endpoint' => 'ok' ],
            'bad' => [ 'endpoint' => 'bad' ],
        ]);

        $this->assertInstanceOf( Response::class, $out['ok'] );
        $this->assertInstanceOf( HttpException::class, $out['bad'] );
    }

    public function test_get_many_error_status_is_still_a_response() : void
    {
        $http = $this->asyncHttp([
            'a' => Create::promiseFor(
                $this->jsonReply( '{"error":"not_found"}', 404 )
            ),
        ]);

        $out      = $http->getMany([ 'a' => [ 'endpoint' => 'a' ]]);
        $response = $this->asResponse( $out['a'] );

        $this->assertSame( 404, $response->status );
        $this->assertSame( 'not_found', $response->body->error );
    }

    public function test_get_many_substitutes_path_tokens() : void
    {
        // The map is keyed by the final path, so this only resolves if the
        // {id} token was replaced before the request was queued.
        $http = $this->asyncHttp([
            'antennas/42' => Create::promiseFor( $this->jsonReply( '{"id":42}' )),
        ]);

        $out = $http->getMany([
            'a' => [ 'endpoint' => '/antennas/{id}', 'query' => [ 'id' => 42 ]],
        ]);

        $this->assertSame( 42, $this->asResponse( $out['a'] )->body->id );
    }

    public function test_get_many_sends_get_with_remaining_query_params() : void
    {
        $captured = [];
        $client   = $this->createMock( ClientInterface::class );
        $client->expects( $this->once() )
            ->method( 'requestAsync' )
            ->willReturnCallback(
                function( string $method, $uri, array $options = [] ) use ( &$captured ) {
                    $captured = [
                        'method'  => $method,
                        'uri'     => $uri,
                        'options' => $options,
                    ];
                    return Create::promiseFor( $this->jsonReply() );
                }
            );

        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $client );
        $http->getMany([
            'a' => [
                'endpoint' => '/antennas/{id}',
                'query'    => [ 'id' => 42, 'page' => 2 ],
            ],
        ]);

        $this->assertSame( 'GET', $captured['method'] );
        $this->assertSame( 'antennas/42', $captured['uri'] );
        $this->assertSame( [ 'page' => 2 ], $captured['options']['query'] );
    }

    public function test_get_many_with_no_requests_returns_empty_array() : void
    {
        $http = $this->asyncHttp( [] );
        $this->assertSame( [], $http->getMany( [] ));
    }

    public function test_get_many_sync_throw_becomes_that_keys_failure() : void
    {
        $http = $this->asyncHttp([
            'ok'  => Create::promiseFor( $this->jsonReply() ),
            'bad' => new \InvalidArgumentException( 'Unable to parse URI' ),
        ]);

        $out = $http->getMany([
            'ok'  => [ 'endpoint' => 'ok' ],
            'bad' => [ 'endpoint' => 'bad' ],
        ]);

        $this->assertInstanceOf( Response::class, $out['ok'] );
        $this->assertInstanceOf( HttpException::class, $out['bad'] );
    }

    public function test_get_many_failure_message_has_no_url() : void
    {
        $http = $this->asyncHttp([
            'bad' => Create::rejectionFor( $this->connectError() ),
        ]);

        $out     = $http->getMany([ 'bad' => [ 'endpoint' => 'bad' ]]);
        $message = $this->asFailure( $out['bad'] )->getMessage();

        $this->assertStringNotContainsString( 'lat=', $message );
        $this->assertStringNotContainsString( 'fake.host.com', $message );
    }

    public function test_get_many_default_does_not_chain_previous() : void
    {
        $http = $this->asyncHttp([
            'bad' => Create::rejectionFor( $this->connectError() ),
        ]);

        $out = $http->getMany([ 'bad' => [ 'endpoint' => 'bad' ]]);

        $this->assertNull( $this->asFailure( $out['bad'] )->getPrevious() );
    }

    public function test_get_many_include_previous_chains_original() : void
    {
        $http = $this->asyncHttp(
            outcomes:        [ 'bad' => Create::rejectionFor( $this->connectError() ) ],
            includePrevious: true
        );

        $out = $http->getMany([ 'bad' => [ 'endpoint' => 'bad' ]]);

        $this->assertInstanceOf(
            ConnectException::class,
            $this->asFailure( $out['bad'] )->getPrevious()
        );
    }

    public function test_get_many_non_exception_rejection_reports_unknown() : void
    {
        $http = $this->asyncHttp([
            'bad' => Create::rejectionFor( 'boom' ),
        ]);

        $out = $http->getMany([ 'bad' => [ 'endpoint' => 'bad' ]]);

        $this->assertSame(
            'HTTP request failed (unknown).',
            $this->asFailure( $out['bad'] )->getMessage()
        );
    }

    public function test_get_many_fulfilled_non_response_is_a_failure() : void
    {
        $http = $this->asyncHttp([
            'bad' => Create::promiseFor( 'not a response' ),
        ]);

        $out = $http->getMany([ 'bad' => [ 'endpoint' => 'bad' ]]);

        $this->assertSame(
            'HTTP client returned an unexpected result.',
            $this->asFailure( $out['bad'] )->getMessage()
        );
    }


    /* UPLOAD TESTS
    ----------------------------------------------------------------------------- */

    public function test_upload_throws_on_unreadable_file() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockClient() );

        $this->expectException( HttpException::class );
        $this->expectExceptionMessage( 'Cannot open file' );
        $http->upload( path: '/accounts/logo', filePath: '/nonexistent/file.csv' );
    }

    public function test_upload_throws_on_non_scalar_param() : void
    {
        $config  = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http    = new HTTP( config: $config, client: $this->mockJsonClient() );
        $tmpFile = $this->createTempFile();

        $this->expectException( HttpException::class );
        $this->expectExceptionMessage( 'Invalid param value' );
        $http->upload(
            path:     '/networks/import-networks',
            filePath: $tmpFile,
            params:   [ 'colour' => ['not', 'scalar'] ]
        );
    }

    public function test_upload_returns_response_object() : void
    {
        $config  = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http    = new HTTP( config: $config, client: $this->mockJsonClient() );
        $tmpFile = $this->createTempFile();

        $response = $http->upload( path: '/accounts/logo', filePath: $tmpFile );
        $this->assertInstanceOf( Response::class, $response );
    }

    public function test_upload_sends_multipart_request() : void
    {
        $captured = [];
        $mock     = $this->createMock( ClientInterface::class );
        $mock->expects( $this->once() )
            ->method( 'request' )
            ->willReturnCallback( function( $method, $uri, $options ) use ( &$captured ) {
                $captured['options'] = $options;
                return new GuzzleResponse( 200, ['Content-Type' => 'application/json'], '{}' );
            });

        $config  = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http    = new HTTP( config: $config, client: $mock );
        $tmpFile = $this->createTempFile();
        $http->upload( path: '/accounts/logo', filePath: $tmpFile );

        $this->assertArrayHasKey( 'multipart', $captured['options'] );
    }

    public function test_upload_includes_extra_params_in_multipart() : void
    {
        $captured = [];
        $mock     = $this->createMock( ClientInterface::class );
        $mock->expects( $this->once() )
            ->method( 'request' )
            ->willReturnCallback( function( $method, $uri, $options ) use ( &$captured ) {
                $captured['options'] = $options;
                return new GuzzleResponse( 200, ['Content-Type' => 'application/json'], '{}' );
            });

        $config  = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http    = new HTTP( config: $config, client: $mock );
        $tmpFile = $this->createTempFile();
        $http->upload(
            path:     '/networks/import-networks',
            filePath: $tmpFile,
            params:   [ 'colour' => '#ff0000' ]
        );

        $names = array_column( $captured['options']['multipart'], 'name' );
        $this->assertContains( 'file', $names );
        $this->assertContains( 'colour', $names );
    }

    public function test_upload_throws_when_path_is_a_directory() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockClient() );

        $this->expectException( HttpException::class );
        $this->expectExceptionMessage( 'Cannot open file' );
        $http->upload( path: '/accounts/logo', filePath: sys_get_temp_dir() );
    }


/* WISDM WRAPPER TESTS
----------------------------------------------------------------------------- */

    public function test_wisdm_get_calls_http_request_with_get_method() : void
    {
        $http = $this->createMock( HTTP::class );
        $http->expects( $this->once() )
            ->method( 'request' )
            ->with(
                path:   '/antennas',
                method: 'GET',
                query:  [],
                body:   []
            )
            ->willReturn( $this->fakeResponse() );

        $wisdm = new Wisdm( http: $http );
        $wisdm->get( '/antennas' );
    }

    public function test_wisdm_post_calls_http_request_with_post_method() : void
    {
        $http = $this->createMock( HTTP::class );
        $http->expects( $this->once() )
            ->method( 'request' )
            ->with(
                path:   '/networks',
                method: 'POST',
                query:  [],
                body:   ['name' => 'test']
            )
            ->willReturn( $this->fakeResponse() );

        $wisdm = new Wisdm( http: $http );
        $wisdm->post( '/networks', body: ['name' => 'test'] );
    }

    public function test_wisdm_patch_calls_http_request_with_patch_method() : void
    {
        $http = $this->createMock( HTTP::class );
        $http->expects( $this->once() )
            ->method( 'request' )
            ->with(
                path:   '/networks/1',
                method: 'PATCH',
                query:  [],
                body:   ['name' => 'updated']
            )
            ->willReturn( $this->fakeResponse() );

        $wisdm = new Wisdm( http: $http );
        $wisdm->patch( '/networks/1', body: ['name' => 'updated'] );
    }

    public function test_wisdm_delete_calls_http_request_with_delete_method() : void
    {
        $http = $this->createMock( HTTP::class );
        $http->expects( $this->once() )
            ->method( 'request' )
            ->with(
                path:   '/networks/1',
                method: 'DELETE',
                query:  [],
                body:   []
            )
            ->willReturn( $this->fakeResponse() );

        $wisdm = new Wisdm( http: $http );
        $wisdm->delete( '/networks/1' );
    }

    public function test_wisdm_upload_calls_http_upload() : void
    {
        $http = $this->createMock( HTTP::class );
        $http->expects( $this->once() )
            ->method( 'upload' )
            ->with(
                path:     '/accounts/logo',
                filePath: '/tmp/logo.png',
                params:   []
            )
            ->willReturn( $this->fakeResponse() );

        $wisdm = new Wisdm( http: $http );
        $wisdm->upload( '/accounts/logo', '/tmp/logo.png' );
    }

    public function test_wisdm_request_passes_through_custom_method() : void
    {
        $http = $this->createMock( HTTP::class );
        $http->expects( $this->once() )
            ->method( 'request' )
            ->with(
                path:   '/test',
                method: 'DELETE',
                query:  [],
                body:   []
            )
            ->willReturn( $this->fakeResponse() );

        $wisdm = new Wisdm( http: $http );
        $wisdm->request( '/test', 'DELETE' );
    }

    public function test_wisdm_get_many_passes_requests_to_http() : void
    {
        $requests = [
            'a' => [ 'endpoint' => '/antennas/{id}', 'query' => [ 'id' => 1 ]],
            'b' => [ 'endpoint' => '/sites' ],
        ];
        $result = [ 'a' => $this->fakeResponse(), 'b' => $this->fakeResponse() ];

        $http = $this->createMock( HTTP::class );
        $http->expects( $this->once() )
            ->method( 'getMany' )
            ->with( requests: $requests )
            ->willReturn( $result );

        $wisdm = new Wisdm( http: $http );
        $this->assertSame( $result, $wisdm->getMany( $requests ));
    }

    public function test_request_transport_failure_is_a_safe_http_exception() : void
    {
        $http = $this->throwingHttp( $this->connectError() );

        $e = $this->failureOf( fn() => $http->request( path: '/test' ));

        $this->assertStringNotContainsString( 'lat=', $e->getMessage() );
        $this->assertStringNotContainsString( 'fake.host.com', $e->getMessage() );
        $this->assertNull( $e->getPrevious() );
    }

    public function test_request_transport_failure_chains_original_when_enabled() : void
    {
        $http = $this->throwingHttp( $this->connectError(), includePrevious: true );

        $e = $this->failureOf( fn() => $http->request( path: '/test' ));

        $this->assertInstanceOf( ConnectException::class, $e->getPrevious() );
    }

    public function test_upload_transport_failure_is_a_safe_http_exception() : void
    {
        $http = $this->throwingHttp( $this->connectError() );
        $tmp  = $this->createTempFile();

        $e = $this->failureOf(
            fn() => $http->upload( path: '/accounts/logo', filePath: $tmp )
        );

        $this->assertStringNotContainsString( 'fake.host.com', $e->getMessage() );
        $this->assertNull( $e->getPrevious() );
    }

    public function test_request_does_not_swallow_non_guzzle_errors() : void
    {
        // Only transport failures are translated. A programming error such
        // as a LogicException must still surface as itself.
        $http = $this->throwingHttp( new \LogicException( 'bug' ));

        $this->expectException( \LogicException::class );
        $http->request( path: '/test' );
    }

    public function test_request_empty_json_body_is_null() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockJsonClient(
            status: 204,
            body:   ''
        ));

        $response = $http->request( path: '/test', method: 'DELETE' );

        $this->assertSame( 204, $response->status );
        $this->assertNull( $response->body );
    }

    public function test_request_whitespace_only_json_body_is_null() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockJsonClient(
            body: "  \n"
        ));

        $this->assertNull( $http->request( path: '/test' )->body );
    }

    /** @return array<string, array{int|null, string}> */
    public static function kindProvider() : array
    {
        return [
            'dns'             => [ 6,    'dns' ],
            'connect'         => [ 7,    'connect' ],
            'timeout'         => [ 28,   'timeout' ],
            'tls'             => [ 60,   'tls' ],
            'no reply'        => [ 52,   'no_reply' ],
            'other errno'     => [ 99,   'unknown' ],
            'no cURL context' => [ null, 'unknown' ],
        ];
    }

    #[DataProvider( 'kindProvider' )]
    public function test_transport_failure_kind( ?int $errno, string $kind ) : void
    {
        $http = $this->throwingHttp( $this->connectError( errno: $errno ));

        $e = $this->failureOf( fn() => $http->request( path: '/test' ));

        $this->assertSame( $kind, $e->kind );
        $this->assertStringNotContainsString( 'fake.host.com', $e->getMessage() );
    }

    public function test_non_transport_failures_have_no_kind() : void
    {
        $config = new Config( host: 'https://fake.host.com', token: 'abc' );
        $http   = new HTTP( config: $config, client: $this->mockClient() );

        $e = $this->failureOf(
            fn() => $http->request( path: '/test', method: 'PUT' )
        );

        $this->assertNull( $e->kind );
    }

    public function test_get_many_failure_carries_kind() : void
    {
        $http = $this->asyncHttp([
            'bad' => Create::rejectionFor( $this->connectError( errno: 28 )),
        ]);

        $out = $http->getMany([ 'bad' => [ 'endpoint' => 'bad' ]]);

        $this->assertSame( 'timeout', $this->asFailure( $out['bad'] )->kind );
    }

    public function test_config_sets_default_connect_timeout() : void
    {
        $config = new Config( host: 'https://custom.host.com', token: 'abc' );
        $this->assertSame( 5, $config->options['connect_timeout'] );
    }

    public function test_config_caller_can_override_connect_timeout() : void
    {
        $config = new Config(
            host: 'https://custom.host.com',
            token: 'abc',
            options: [ 'connect_timeout' => 1 ]
        );
        $this->assertSame( 1, $config->options['connect_timeout'] );
    }


/* HELPERS
----------------------------------------------------------------------------- */

    private function mockClient(
        int    $status      = 200,
        string $contentType = 'text/plain',
        string $body        = ''
    ) : ClientInterface
    {
        $mock = $this->createStub( ClientInterface::class );
        $mock->method( 'request' )->willReturn(
            new GuzzleResponse( $status, ['Content-Type' => $contentType], $body )
        );
        return $mock;
    }

    private function mockJsonClient(
        int    $status = 200,
        string $body   = '{}'
    ) : ClientInterface
    {
        return $this->mockClient(
            status:      $status,
            contentType: 'application/json; charset=utf-8',
            body:        $body
        );
    }

    /**
     * Builds an HTTP object whose requestAsync() answers from a map keyed by
     * request path. An exception in the map is thrown instead of returned.
     *
     * This is the closure worth noticing: the stub's answer depends on the
     * arguments it receives, which a fixed willReturn() cannot express, so
     * willReturnCallback() takes a closure that looks the path up.
     *
     * @param array<string, mixed> $outcomes
     */
    private function asyncHttp(
        array $outcomes,
        bool $includePrevious = false
    ) : HTTP
    {
        $client = $this->createStub( ClientInterface::class );
        $client->method( 'requestAsync' )->willReturnCallback(
            function( string $method, $uri, array $options = [] ) use ( $outcomes ) {
                $outcome = $outcomes[ $uri ];
                if( $outcome instanceof \Throwable ) { throw $outcome; }
                return $outcome;
            }
        );

        $config = new Config(
            host: 'https://fake.host.com',
            token: 'abc',
            includePrevious: $includePrevious
        );

        return new HTTP( config: $config, client: $client );
    }

    private function jsonReply(
        string $body   = '{}',
        int $status = 200
    ) : GuzzleResponse
    {
        return new GuzzleResponse(
            $status, ['Content-Type' => 'application/json'], $body
        );
    }

    private function connectError( ?int $errno = null ) : ConnectException
    {
        // Same shape as the real message: the cURL number comes first and the
        // URL, with its coordinates, comes last. Without a number there is
        // nothing for failureKind() to read, which is the 'unknown' case.
        $prefix = $errno === null
            ? 'Connection problem'
            : "cURL error {$errno}: simulated failure";

        return new ConnectException(
            "{$prefix} for https://fake.host.com/x?lat=1&lng=2",
            new Request( 'GET', 'https://fake.host.com/x?lat=1&lng=2' )
        );
    }

    /**
     * getMany() results are Response|HttpException. These two narrow the type
     * so PHPStan allows method calls, and fail with a readable message when a
     * test gets the other kind.
     */
    private function asResponse( Response|HttpException $outcome ) : Response
    {
        if( !$outcome instanceof Response ) {
            $this->fail( 'Expected a Response, got: ' . $outcome->getMessage() );
        }
        return $outcome;
    }

    private function asFailure( Response|HttpException $outcome ) : HttpException
    {
        if( !$outcome instanceof HttpException ) {
            $this->fail( 'Expected an HttpException, got a Response.' );
        }
        return $outcome;
    }

    private function fakeResponse() : Response
    {
        return new Response(
            status:        200,
            statusMessage: 'OK',
            headers:       [],
            contentType:   'application/json',
            body:          new \stdClass()
        );
    }

    private function createTempFile() : string
    {
        $path = tempnam( sys_get_temp_dir(), 'wisdm_test_' );
        file_put_contents( $path, 'test,data' );
        return $path;
    }

        /**
         * Runs $test with one environment variable removed everywhere ENV might
         * read it, then restores exactly what was there, including the case where
         * it was absent from one of the three places.
         *
         * Closure worth noticing: the helper owns the setup and teardown, and the
         * closure is the part that differs per test. Doing the restore in a
         * finally here means no test can forget it or skip it by throwing.
         */
    private function withoutEnv( string $name, callable $test ) : void
    {
        $getenv      = getenv( $name );
        $hadEnv      = array_key_exists( $name, $_ENV );
        $hadServer   = array_key_exists( $name, $_SERVER );
        $envValue    = $_ENV[ $name ]    ?? null;
        $serverValue = $_SERVER[ $name ] ?? null;

        putenv( $name );
        unset( $_ENV[ $name ], $_SERVER[ $name ] );

        try { $test(); }
        finally
        {
            if( $getenv !== false ) { putenv( "{$name}={$getenv}" ); }
            if( $hadEnv )    { $_ENV[ $name ]    = $envValue; }
            if( $hadServer ) { $_SERVER[ $name ] = $serverValue; }
        }
    }

    /**
     * An HTTP object whose client throws $error for every request.
     */
    private function throwingHttp(
        \Throwable $error,
        bool $includePrevious = false
    ) : HTTP
    {
        $client = $this->createStub( ClientInterface::class );
        $client->method( 'request' )->willThrowException( $error );

        $config = new Config(
            host: 'https://fake.host.com',
            token: 'abc',
            includePrevious: $includePrevious
        );

        return new HTTP( config: $config, client: $client );
    }

    /**
     * Another closure to notice: expectException() can't also inspect the
     * exception it catches, and these tests need to check the message and
     * the previous exception. This helper takes the call as a closure, runs
     * it, and hands back the exception so the test can assert on it.
     */
    private function failureOf( callable $call ) : HttpException
    {
        try { $call(); }
        catch( HttpException $e ) { return $e; }

        $this->fail( 'Expected an HttpException.' );
    }
}