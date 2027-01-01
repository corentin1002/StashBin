<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

// Both ends of signing in through the company's provider: the button of the
// sign-in page leads here, and so does the provider's answer. Nothing is shown,
// and the address, which holds a code, is left at once.
security_headers();

$settings = sso_settings(config());
if ($settings === null || !auth_enabled()) {
    header('Location: index.php' . lang_param());
    exit;
}
try {
    if (!isset($_GET['state']) && !isset($_GET['error'])) {
        if (current_user() !== null) {
            header('Location: index.php' . lang_param());
            exit;
        }
        sso_begin($settings, remember: field($_GET, 'remember') === '1');
    }
    $outcome = sso_finish($settings, $_GET);
} catch (DirectoryUnavailable $e) {
    log_breakdown('sso', $e);
    $outcome = 'down';
}
if ($outcome === 'expired' && current_user() !== null) {
    // The other tab was quicker.
    header('Location: index.php' . lang_param());
    exit;
}
if (is_string($outcome)) {
    $_SESSION['sso_refused'] = $outcome === 'refused';
    leave_notice('login', "sso.$outcome", ['label' => $settings['label']], refused: true);
}
// Whoever this browser was kept signed in as is not who signs in now.
$next = wanted_page();
forget_login();
open_session($outcome);
if ($outcome['remember']) {
    remember_login($outcome);
}
header("Location: $next.php" . lang_param());
