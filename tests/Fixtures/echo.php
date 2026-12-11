<?php

declare( strict_types = 1 );

// Router script for PHP's built-in server. Every request gets the same
// answer: a JSON description of what arrived. Not a test itself, because
// PHPUnit only collects files ending in Test.php.

header( 'Content-Type: application/json' );

$files = [];
foreach( $_FILES as $field => $file )
{
    $files[ $field ] = [
        'name'    => $file['name'],
        'size'    => $file['size'],
        'error'   => $file['error'],
        'content' => is_uploaded_file( $file['tmp_name'] )
            ? file_get_contents( $file['tmp_name'] )
            : null,
    ];
}

echo json_encode([
    'method'  => $_SERVER['REQUEST_METHOD'],
    'uri'     => $_SERVER['REQUEST_URI'],
    'api_key' => $_SERVER['HTTP_X_API_KEY'] ?? null,
    'files'   => $files,
    'post'    => $_POST,
]);