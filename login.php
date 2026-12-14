<?php
// Sign-in page. POST password=… signs in, POST logout=1 signs out.

require_once __DIR__ . '/bootstrap.php';

use App\Security\Auth;
use App\Security\LoginThrottle;
use App\Security\RequestGuard;
use App\Services;

$h = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
$auth = Auth::fromGlobals();

// Only return to a page of this app, never to another site.
$next = $_POST['next'] ?? $_GET['next'] ?? '';
if (!is_string($next) || !str_starts_with($next, $base) || str_starts_with($next, '//') || preg_match('/[\\\\\x00-\x1f]/', $next)) {
    $next = $base;
}

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
$redirect = static function (string $to): never {
    header('Location: ' . $to, true, 303);
    exit;
};

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!RequestGuard::isSameOrigin($_SERVER)) {
        http_response_code(403);
        $error = 'This request came from another website.';
    } elseif (isset($_POST['logout'])) {
        setcookie(Auth::COOKIE, '', $auth->cookieOptions($base, 1));
        $redirect($base . 'login.php');
    } elseif ($auth->hasPassword()) {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        try {
            $throttle = new LoginThrottle((new Services(null, __DIR__))->varDir());
            if (!$throttle->attempt($ip)) {
                http_response_code(429);
                $error = 'Too many attempts. Try again in 15 minutes.';
            } elseif ($auth->verifyPassword($password)) {
                $throttle->clear($ip);
                $expires = time() + Auth::LIFETIME;
                setcookie(Auth::COOKIE, $auth->token($expires), $auth->cookieOptions($base, $expires));
                $redirect($next);
            } else {
                http_response_code(401);
                $error = 'Wrong password.';
            }
        } catch (RuntimeException $e) {
            error_log('[MMR login] ' . $e->getMessage());
            http_response_code(500);
            $error = 'Sign-in is unavailable: the server cannot write to var/.';
        }
    }
} elseif ($auth->isAllowed()) {
    $redirect($next);
}
if (!$auth->hasPassword()) {
    http_response_code(403);
}
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in · MMR</title>
    <meta name="robots" content="noindex, nofollow">
    <script>
        try {
            var t = localStorage.getItem('theme');
            if (t === 'dark' || (t === null && matchMedia('(prefers-color-scheme: dark)').matches)) document.documentElement.classList.add('dark-theme');
        } catch (e) { /* storage blocked */ }
    </script>
    <link rel="stylesheet" href="<?= $h($base) ?>styles.css?v=2.1.2">
    <style>
        body { display: grid; place-items: center; padding: 1rem; }
        .login { width: 100%; max-width: 22rem; background: var(--bg-panel); border: 1px solid var(--border); border-radius: var(--radius); padding: 1.75rem; display: grid; gap: .9rem; line-height: 1.5; }
        .login h1 { font-size: 1.4rem; }
        .login input { width: 100%; min-height: 44px; padding: 0 .9rem; font-size: 1rem; color: var(--text-main); background: var(--bg-input); border: 1px solid var(--border); border-radius: 8px; }
        .login input:focus-visible, .login button:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
        .login button { min-height: 44px; font-size: 1rem; font-weight: 600; cursor: pointer; border: 0; border-radius: 8px; background: var(--text-main); color: var(--bg-panel); }
        .login code { font-family: ui-monospace, Consolas, monospace; font-size: .9em; }
    </style>
</head>
<body>
<?php if ($auth->hasPassword()): ?>
    <form class="login" method="post" action="<?= $h($base) ?>login.php">
        <h1>My Media Ranking</h1>
        <input type="hidden" name="next" value="<?= $h($next) ?>">
        <label for="password">Password</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required autofocus>
        <?php if ($error !== ''): ?><p role="alert"><?= $h($error) ?></p><?php endif; ?>
        <button type="submit">Sign in</button>
    </form>
<?php else: ?>
    <main class="login">
        <h1>No password set</h1>
        <p>This site stays closed until it has a password. On the server, run:</p>
        <p><code>php bin/console app:set-password</code></p>
    </main>
<?php endif; ?>
</body>
</html>
