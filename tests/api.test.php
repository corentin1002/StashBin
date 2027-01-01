<?php
// Business rules of the API, tested over HTTP against the real application.
// The tests run inside the container: they can therefore compare the HTTP
// response with what is actually written to the database.
declare(strict_types=1);

require __DIR__ . '/lib.php';
require dirname(__DIR__) . '/src/bootstrap.php';

$base = getenv('STASHBIN_URL') ?: 'http://127.0.0.1';
$user = getenv('STASHBIN_USER') ?: 'tester';
$pass = getenv('STASHBIN_PASS') ?: 'testpassword';

$http = new Http($base);
$token = $http->login($user, $pass);

// The files below share the variables above, and run in this order.
foreach ([
    'storage',
    'creation',
    'resending',
    'basic',
    'encryption',
    'tokens',
    'rules', 'closed',
    'reading',
    'deletion',
    'ownership',
    'races',
    'accounts',
    'protocol',
    'update',
] as $part) {
    require __DIR__ . "/api/$part.php";
}

exit(summary('API business rules'));
