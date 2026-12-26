<?php
// Security regressions: what must never become possible again.
// Every test corresponds to a guarantee the README makes.
declare(strict_types=1);

require __DIR__ . '/lib.php';
require dirname(__DIR__) . '/src/bootstrap.php';

$base = getenv('STASHBIN_URL') ?: 'http://127.0.0.1';
$user = getenv('STASHBIN_USER') ?: 'tester';
$pass = getenv('STASHBIN_PASS') ?: 'testpassword';

$http = new Http($base);
$token = $http->login($user, $pass);

// An account made for one test, signed in unless told otherwise.
$account = static function (string $name, bool $admin = false) use ($base): array {
    $id = create_account($name, password_hash('a long password', PASSWORD_DEFAULT), $admin);
    $browser = new Http($base);
    $browser->login($name, 'a long password');
    return [$id, $browser];
};
$user_row = static function (int $id): array|false {
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    $stmt->closeCursor();
    return $row;
};
$invitation = static function (Http $admin): string {
    preg_match('/data-path="invite\.php#([\w-]+)"/', $admin->get('/invitations.php')->body, $m);
    return $m[1] ?? '';
};

// The files below share the variables above, and run in this order.
foreach ([
    'exposure',
    'session',
    'storage',
    'inventory',
    'administration',
    'invitations',
    'tokens',
    'injection',
] as $part) {
    require __DIR__ . "/security/$part.php";
}

exit(summary('Security regressions'));
