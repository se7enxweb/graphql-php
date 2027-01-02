<?php

declare(strict_types=1);

// PHPUnit has no version for PHP 7.1 without known advisories, so this small script checks there
// that validation works for a query that names a field twice.

use GraphQL\GraphQL;
use GraphQL\Utils\BuildSchema;

require __DIR__ . '/../vendor/autoload.php';

$schema = BuildSchema::build('type Query { a: Query b: String }');
$result = GraphQL::executeQuery($schema, '{ a { b } a { b } ...F } fragment F on Query { a { b } }')->toArray();

if (isset($result['errors'])) {
    echo json_encode($result), "\n";
    exit(1);
}

echo 'Validation works on PHP ', PHP_VERSION, "\n";
