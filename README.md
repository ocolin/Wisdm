# WISDM

## What is it?

This is a PHP REST client for the WISDM API interface. WISDM is a service for wireless ISPs that provides the ability to determine which areas are serviceable from a wireless access point.

---
## Table of Contents

- [What is it?](#what-is-it)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
  - [Instantiation with environment variables](#instantiation-with-environment-variables)
  - [Instantiation with constructor arguments](#instantiation-with-constructor-arguments)
  - [Optional arguments](#optional-arguments)
  - [Choosing the host](#choosing-the-host)
- [Response](#response)
- [Errors and exceptions](#errors-and-exceptions)
  - [Why failure messages are short](#why-failure-messages-are-short)
- [Path Parameter Interpolation](#path-parameter-interpolation)
- [Methods](#methods)
  - [GET](#get)
  - [GET MANY](#get-many)
  - [POST](#post)
  - [PATCH](#patch)
  - [DELETE](#delete)
  - [REQUEST](#request)
  - [UPLOAD](#upload)
- [Background jobs](#background-jobs)
- [Running the tests](#running-the-tests)
- [Upgrade notes](#upgrade-notes)

---
## Requirements

- PHP ^8.3
- guzzlehttp/guzzle ^7.10 || ^8.0
- guzzlehttp/promises ^2.6 || ^3.2 (installed with Guzzle, listed here because `getMany()` uses it directly)
- ocolin/global-type ^2.0

---
## Installation

```
composer require ocolin/wisdm
```
---
## Configuration

Wisdm requires two pieces of information: the server hostname and your authentication token. These can be configured via environment or through constructor arguments using a Config data object. A constructor argument always wins over the environment.

| Environment name | Constructor argument | Type   | Description          |
|------------------|----------------------|--------|----------------------|
| WISDM_API_HOST   | $host                | string | Server hostname      |
| WISDM_API_TOKEN  | $token               | string | Authentication token |

If neither the argument nor the environment variable is set, a `ConfigException` is thrown.

The token is sent on every request in the `X-API-Key` header. This is set once when the client is built, so you never need to handle it yourself.

### Instantiation with environment variables

```php
// Manual variables for demonstration
$_ENV['WISDM_API_HOST']  = 'https://wisdm.wirelesscoverage.com/api';
$_ENV['WISDM_API_TOKEN'] = 'abcdefg';
$wisdm = new Ocolin\Wisdm\Wisdm();
```

### Instantiation with constructor arguments

```php
$wisdm = new Ocolin\Wisdm\Wisdm(
    config: new Ocolin\Wisdm\Config(
         host: 'https://wisdm.wirelesscoverage.com/api',
        token: 'abcdefg'
    )
);
```

### Optional arguments

The Config object accepts two optional arguments.

| Argument         | Type  | Default   | Description                                                                         |
|------------------|-------|-----------|-------------------------------------------------------------------------------------|
| $options         | array | see below | Guzzle HTTP options, such as timeouts or SSL verification                           |
| $includePrevious | bool  | false     | Keep the original Guzzle exception on any failed request (see [below](#why-failure-messages-are-short)) |

Guzzle options override these defaults:

Guzzle options override these defaults:

| Option          | Default | Meaning                                              |
|-----------------|---------|------------------------------------------------------|
| timeout         | 20      | seconds allowed for the whole request                |
| connect_timeout | 5       | seconds allowed to establish the connection          |
| verify          | true    | verify the server's TLS certificate                  |

`connect_timeout` keeps an unreachable host from using up the whole `timeout`, which matters most for `getMany()`, where the total time is about that of the slowest request. Set it lower on a fast network, or to `0` to wait indefinitely:

    new Ocolin\Wisdm\Config( options: [ 'timeout' => 20, 'connect_timeout' => 3 ] )
---
```php
// Manual variables for demonstration
$_ENV['WISDM_API_HOST']  = 'https://wisdm.wirelesscoverage.com/api';
$_ENV['WISDM_API_TOKEN'] = 'abcdefg';
$wisdm = new Ocolin\Wisdm\Wisdm(
    config: new Ocolin\Wisdm\Config( options: [ 'timeout' => 60 ] )
);
```

The options are passed to Guzzle when the client is built. Guzzle 8 rejects malformed option values at that point, so an invalid option fails immediately with an exception instead of on the first request.

A `headers` entry in `$options` is silently dropped. The authentication header is applied by the client and cannot be replaced or extended.

`$includePrevious` is deliberately not read from the environment. It can only be changed in the code that builds the client.

### Choosing the host

The base URL shown in WISDM's own help documentation (the regional `{region}.wisdm.ai` form) does not currently work, and WISDM support confirmed it was not yet ready. Use this base URL instead:

```
https://wisdm.wirelesscoverage.com/api
```

---
## Response

Every request method returns a Response object with these properties:

| Name          | Type    | Description                                       |
|---------------|---------|---------------------------------------------------|
| status        | integer | HTTP status code                                  |
| statusMessage | string  | HTTP status message                               |
| headers       | array   | HTTP response headers                             |
| contentType   | string  | HTTP `Content-Type` header, including any charset |
| body          | mixed   | API payload, see below                            |

The value of `body` depends on `contentType`:

| Content type                                  | `body`                                                                                           | Typical endpoints                        |
|-----------------------------------------------|--------------------------------------------------------------------------------------------------|------------------------------------------|
| contains `application/json`, with content     | the decoded value: a `stdClass` for a JSON object, an array for a JSON array, or a scalar        | almost every endpoint, including GeoJSON |
| contains `application/json`, empty            | `null`                                                                                           | a `204` from a DELETE                    |
| anything else                                 | the raw body as a string                                                                         | CSV reports, PNG images, PDF reports     |

```php
$response = $wisdm->get( endpoint: '/map-data-sources/{id}/raster-image', query: [ 'id' => 12 ] );

if( str_contains( $response->contentType, 'image/png' )) {
    file_put_contents( 'layer.png', $response->body );
}
```

`GET /background-tasks/{id}/download` is an ordinary JSON response. It contains a link to the file, which the caller downloads separately.

A body that claims to be JSON but cannot be decoded throws an `HttpException`.

---
## Errors and exceptions

HTTP error statuses do **not** throw. A 404 or 500 comes back as a normal Response, so check `status`:

```php
$response = $wisdm->get( endpoint: '/antennas/{id}', query: [ 'id' => 99999 ] );

if( $response->status === 404 ) {
    echo $response->body->error;    // "not_found"
}
```

Exceptions are thrown for problems before or beneath HTTP:

| Exception         | When                                                                                                                                                      |
|-------------------|-----------------------------------------------------------------------------------------------------------------------------------------------------------|
| `ConfigException` | Host or token is missing from both the constructor and the environment                                                                                    |
| `HttpException`   | Invalid HTTP method, unreadable upload file, non-scalar upload field, undecodable JSON, or any transport failure (timeout, refused connection) on any method |

Request methods never throw Guzzle exceptions. Every transport failure becomes an `HttpException`. The one place an unwrapped error can surface is construction: Guzzle 8 validates `options` when the client is built, so a malformed option throws from the `Wisdm` constructor, before any request.

`getMany()` is the one exception to throwing: it returns the `HttpException` for a failed request under that request's key instead of throwing it. See [GET MANY](#get-many).

### Why failure messages are short

Guzzle's own exception messages contain the full request URL. For queries that carry customer coordinates, that would put them into logs and alert emails. The `HttpException` message therefore names only the failure type, for example `HTTP request failed (GuzzleHttp\Exception\ConnectException, timeout).`

For transport failures, `$e->kind` says why, using a fixed vocabulary:

| `kind`     | Meaning                                              |
|------------|------------------------------------------------------|
| `dns`      | the host name could not be resolved                  |
| `connect`  | the connection could not be made (refused, unreachable) |
| `timeout`  | a connect or total timeout                           |
| `tls`      | a TLS or certificate problem                         |
| `no_reply` | the server closed the connection without replying    |
| `unknown`  | anything else, or no cURL detail available           |

`kind` is `null` on an `HttpException` that is not a transport failure, such as an invalid method or undecodable JSON.

To get the original Guzzle exception while debugging, turn on `includePrevious` and read it with `getPrevious()`:

```php
$debug = new Ocolin\Wisdm\Wisdm(
    config: new Ocolin\Wisdm\Config( includePrevious: true )
);
```

**Warning:** the chained exception's message contains the full URL, including query parameters, and the exception holds the request object, whose headers include `X-API-Key`. Anything that logs, dumps or serializes the exception can reveal the API token as well as the coordinates. Only enable this for a client whose exceptions go somewhere you trust.

Because the setting belongs to the Config, you can keep a strict client and a debugging client side by side:

```php
$strict = new Ocolin\Wisdm\Wisdm( config: new Ocolin\Wisdm\Config() );
$debug  = new Ocolin\Wisdm\Wisdm(
    config: new Ocolin\Wisdm\Config( includePrevious: true )
);
```

`includePrevious` affects transport failures only (connection errors and timeouts). An undecodable JSON body is an `HttpException` with no previous exception either way.

---
## Path Parameter Interpolation

Any elements or properties of a $query argument that match variable tokens in the URI endpoint path will be replaced with the values of those elements. Tokens that are used this way are removed from the query string, and whatever remains is sent as ordinary query parameters. Please see the method examples below.

---
## Methods

The `$query` and `$body` arguments accept either an array or an object.

### GET

Get a resource from the API.

```php
$output = $wisdm->get(
    endpoint: '/antennas/{id}', query: [ 'id' => 12 ]
);
```

### GET MANY

Send several GET requests at the same time. The requests overlap inside one process, so the whole call takes about as long as the slowest request instead of the sum of all of them. This is meant for a handful of requests. There is no limit on how many run at once, so it is not intended for hundreds.

Each request is an array with an `endpoint` and an optional `query`. The results come back under the same keys, in the same order.

```php
$results = $wisdm->getMany([
    'antenna' => [
        'endpoint' => '/antennas/{id}',
        'query'    => [ 'id' => 12 ],
    ],
    'site' => [
        'endpoint' => '/sites/{id}',
        'query'    => [ 'id' => 34 ],
    ],
]);

foreach( $results as $key => $result )
{
    if( $result instanceof Ocolin\Wisdm\Exceptions\HttpException ) {
        // No usable reply at all: connection failure, timeout, bad JSON.
        error_log( "{$key}: " . $result->getMessage() );
        continue;
    }

    // A reply arrived, but it may still be an error status.
    if( $result->status !== 200 ) { continue; }

    // ...use $result->body
}
```

Every key holds one of two things, so check both:

- **`HttpException`**: the request never produced a usable reply.
- **`Response`**: a reply arrived. It can still carry a 404 or a 500.

One failed request never hides the others, and `getMany()` itself does not throw for a failed request. The failure messages are deliberately short, and the original exception is only attached when `includePrevious` is on. See [Why failure messages are short](#why-failure-messages-are-short).

### POST

Create a resource on the API.

```php
$output = $wisdm->post(
    endpoint: '/networks',
    body: [
        'name'  => 'MySiteName',
        'color' => '#808080'
    ]
);
```

### PATCH

Update a resource on the API.

```php
$output = $wisdm->patch(
    endpoint: '/networks/{id}',
    query: [ 'id' => 1234 ],
    body: [ 'name' => 'MyNewSiteName' ]
);
```

### DELETE

Delete a resource on the API.

```php
$output = $wisdm->delete(
    endpoint: '/networks/{id}',
    query: [ 'id' => 1234 ]
);
```

### REQUEST

In case changes are made to the API, a generic request function is available. The method must be one of GET, POST, PATCH or DELETE, which are the only methods the WISDM API uses. Anything else throws an `HttpException`.

```php
$output = $wisdm->request(
     endpoint: '/antennas/{id}',
       method: 'GET',
        query: [ 'id' => 12 ]
);
```

### UPLOAD

Several API calls use a multipart request body for uploading files and data. The `upload()` function is used for those.

```php
$output = $wisdm->upload(
    endpoint: '/networks/import-networks',
    filePath: __DIR__ . '/sites_template.csv',
    params: [
        'colour'          => '#808080',
        'site_name_field' => 'Site_Name'
    ]
);
```

- The file is always sent in a field named `file`, which is what every upload endpoint expects. Only one file can be sent per request.
- `params` are the extra form fields. Each value must be a string, number or boolean. Anything else throws an `HttpException`.
- A file that does not exist, is a directory, or cannot be read throws an `HttpException` before any request is sent.
- The endpoints that take uploads are `/accounts/logo`, `/accounts/logo/installer`, `/networks/import-networks`, `/networks/import-isotropic` and `/map-data-sources/vector-geojson/csv`.

---
## Background jobs

Some endpoints start work on the server and return immediately. For example, `/map-data-sources/vector-geojson/csv` returns a job id. The client does not poll for you. Check progress with `GET /background-tasks/{id}`, and when a job produces a file, `GET /background-tasks/{id}/download` returns a link to it.

---
## Running the tests

The suite names are case sensitive.

```bash
./vendor/bin/phpunit                          # unit tests only (the default)
./vendor/bin/phpunit --testsuite Integration  # integration tests only
```

- **Unit tests** need no setup. They load the fake values from `.env.example` and replace the HTTP client with a stub, so nothing touches the network.
- **Integration tests** are in two groups. `LocalServerTest` starts a throwaway PHP server on 127.0.0.1 and needs no credentials, so it covers uploads and request building without touching WISDM (it runs on macOS and Linux). The other integration tests call the live WISDM API, so copy `.env.example` to `.env`, fill in real credentials, and run them separately from the unit suite, because they overwrite the environment with the real values.
- The package supports Guzzle 7 and 8. To test the oldest versions it allows, run `composer update --prefer-lowest --prefer-stable` and then the suites, and `composer update` afterward to return to the latest.

---
## Upgrade notes

### 4.1.0

- `HttpException` has a new `kind` property for transport failures: `dns`, `connect`, `timeout`, `tls`, `no_reply` or `unknown`. It is `null` for every other `HttpException`. The constructor's unused `$code` argument was replaced by `$kind`, so `new HttpException( message: ..., previous: ... )` works as before.
- A default `connect_timeout` of 5 seconds is now applied. Connections that took longer than 5 seconds to establish used to succeed within the 20 second `timeout` and now fail. To restore the old behavior, pass `options: [ 'connect_timeout' => 0 ]`.

### 4.0.0

- **Breaking:** the authentication token is now read from `WISDM_API_TOKEN`. Earlier versions read `WISDM_API_KEY`, and that name is no longer used. If your environment sets the old name, rename it, or you will get a `ConfigException` ("Token is not set"). Passing `token:` to `Config` is unaffected.
- **Breaking:** transport failures (timeouts, refused connections) on `get()`, `post()`, `patch()`, `delete()`, `request()` and `upload()` now throw `HttpException` instead of a Guzzle exception. Change `catch( GuzzleException $e )` to `catch( HttpException $e )`. HTTP error statuses are unchanged: they still come back as ordinary `Response` objects.
- `composer.json` now declares `php: ^8.3`. Earlier releases declared no minimum, but the code uses typed class constants, which need PHP 8.3.
- An empty JSON body, such as a `204`, now gives `body` as `null` instead of throwing a decode error.
- `Wisdm::getMany()` is new, for concurrent GET requests.
- `Config` has a new optional `$includePrevious` argument, off by default. It controls whether the original Guzzle exception is attached to the `HttpException` of a failed request.
- Guzzle 8 is now supported alongside Guzzle 7.