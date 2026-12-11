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

| Option  | Default |
|---------|---------|
| timeout | 20      |
| verify  | true    |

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
| contains `application/json`, empty            | `null`