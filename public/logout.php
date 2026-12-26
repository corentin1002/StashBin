<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
start_session();

// Only the button signs anyone out. As a plain link, any page on the web could
// do it to a visitor by pointing there.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && check_csrf(field($_POST, 'csrf'))) {
    forget_login();
    $_SESSION = [];
    session_destroy();
}

// The creation page sends whoever has no session on to sign in.
header('Location: index.php' . lang_param());
