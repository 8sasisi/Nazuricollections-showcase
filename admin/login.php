<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/admin-auth.php';
start_app_session();

function complete_admin_login(array $user): never
{
    audit_log((int) $user['id'], 'login.success', 'user', (int) $user['id']);
    session_regenerate_id(true);
    unset($_SESSION['csrf_token'], $_SESSION['pending_admin_login']);
    $_SESSION['admin'] = [
        'id' => (int) $user['id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'role' => $user['role'],
        'auth_version' => (int) $user['auth_version'],
        'permissions' => admin_permissions((int) $user['id']),
    ];
    $_SESSION['last_activity'] = time();
    header('Location: /admin/dashboard.php');
    exit;
}

$brandName = 'Grant Fashion';
$brandLogo = null;
$brandInitials = 'GF';
try {
    $brand = brand_identity();
    $brandName = $brand['name'];
    $brandInitials = $brand['initials'];
    $brandLogo = brand_logo_url($brand['logo_id']);
} catch (Throwable $error) {
    app_log('Brand identity unavailable on sign-in page: ' . $error->getMessage());
}

if (current_admin()) {
    header('Location: /admin/dashboard.php');
    exit;
}

$pendingLogin = $_SESSION['pending_admin_login'] ?? null;
$pendingTwoFactor = is_array($pendingLogin)
    && isset($pendingLogin['id'], $pendingLogin['auth_version'], $pendingLogin['email'], $pendingLogin['expires_at'])
    && (int) $pendingLogin['expires_at'] > time();
if (!$pendingTwoFactor && isset($_SESSION['pending_admin_login'])) {
    unset($_SESSION['pending_admin_login']);
}

$errorMessage = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'cancel_two_factor') {
            unset($_SESSION['pending_admin_login'], $_SESSION['csrf_token']);
            $pendingTwoFactor = false;
            $errorMessage = 'Verification cancelled. Sign in again to continue.';
        } elseif ($pendingTwoFactor) {
            $pending = $_SESSION['pending_admin_login'];
            $user = find_admin_by_id((int) $pending['id']);
            $userStillValid = $user !== null
                && (bool) $user['is_active']
                && (bool) $user['totp_enabled']
                && (int) $user['auth_version'] === (int) $pending['auth_version']
                && hash_equals((string) $pending['email'], (string) $user['email']);
            $email = $userStillValid ? (string) $user['email'] : (string) $pending['email'];
            $throttled = login_is_throttled($email, $ip);
            $code = trim((string) ($_POST['totp_code'] ?? ''));
            $verifiedCode = false;
            if ($userStillValid && !$throttled && $user['totp_secret_encrypted'] !== null) {
                $verifiedCode = verify_totp(totp_secret_decrypt($user['totp_secret_encrypted']), $code);
            }
            if ($userStillValid && !$verifiedCode && !$throttled) {
                $verifiedCode = verify_recovery_code((int) $user['id'], $code);
            }
            record_login_attempt($email, $ip, $userStillValid && $verifiedCode);
            if ($userStillValid && $verifiedCode) {
                complete_admin_login($user);
            }
            audit_log($userStillValid ? (int) $user['id'] : null, 'login.failure');
            $errorMessage = 'Unable to verify with those details. Please try again.';
        } else {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');
            $validEmail = filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 254;
            $throttled = login_is_throttled($validEmail ? $email : 'invalid', $ip);
            $user = $validEmail && !$throttled ? find_admin_by_email($email) : null;
            $passwordForCheck = strlen($password) <= 128 ? $password : '';
            $validPassword = password_verify(
                $passwordForCheck,
                $user['password_hash'] ?? '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$ZUeOON/+8ZYzO6F8L2ppxbY+8NdD8o/H7AJoPSQyBA4'
            );
            $valid = $user !== null && (bool) $user['is_active'] && $validPassword;

            if ($valid && (bool) $user['totp_enabled']) {
                if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
                    $rehash = database()->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
                    $rehash->execute([
                        'hash' => password_hash($password, PASSWORD_ARGON2ID),
                        'id' => $user['id'],
                    ]);
                }
                session_regenerate_id(true);
                unset($_SESSION['csrf_token']);
                $_SESSION['pending_admin_login'] = [
                    'id' => (int) $user['id'],
                    'auth_version' => (int) $user['auth_version'],
                    'email' => (string) $user['email'],
                    'expires_at' => time() + 300,
                ];
                $pendingTwoFactor = true;
            } else {
                record_login_attempt($validEmail ? $email : 'invalid', $ip, $valid);
                if ($valid && $user) {
                    if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
                        $rehash = database()->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
                        $rehash->execute([
                            'hash' => password_hash($password, PASSWORD_ARGON2ID),
                            'id' => $user['id'],
                        ]);
                    }
                    complete_admin_login($user);
                }
                audit_log($user ? (int) $user['id'] : null, 'login.failure');
                $errorMessage = 'Unable to sign in with those details.';
            }
        }
    }
} catch (Throwable $error) {
    app_log('Administrator login failed: ' . $error->getMessage());
    http_response_code(503);
    $errorMessage = 'Sign-in is temporarily unavailable. Please try again later.';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sign in | Usimamizi — <?= escape_html($brandName) ?></title>
  <link rel="stylesheet" href="/assets/css/admin.css?v=20261219f">
  <script src="/assets/js/brand.js" defer></script>
</head>
<body class="login-page">
  <main class="login-card">
    <a class="admin-brand login-brand" href="/"><span class="admin-brand-logo-frame"><span class="admin-brand-mark" data-brand-initials aria-hidden="true"><?= escape_html($brandInitials) ?></span><?= $brandLogo !== null ? '<img class="admin-brand-logo" data-brand-image src="' . escape_html($brandLogo) . '" alt="' . escape_html($brandName . ' logo') . '" hidden>' : '' ?></span><span class="admin-brand-copy"><span class="admin-brand-name"><?= escape_html($brandName) ?></span><span class="admin-brand-subtitle">Usimamizi</span></span></a>
    <h1><?= $pendingTwoFactor ? 'Verify your identity' : 'Administrator sign in' ?></h1>
    <p><?= $pendingTwoFactor ? 'Enter your authenticator code or a one-time recovery code. This verification expires in five minutes.' : 'Access is limited to authorized administrators.' ?></p>
    <?php if ($errorMessage !== ''): ?>
      <p class="notice notice-error" role="alert"><?= escape_html($errorMessage) ?></p>
    <?php endif; ?>
    <?php if ($pendingTwoFactor): ?>
      <form method="post" action="/admin/login.php">
        <?= csrf_field() ?>
        <label for="totp_code">Verification code</label>
        <input id="totp_code" name="totp_code" inputmode="numeric" autocomplete="one-time-code" maxlength="32" required autofocus>
        <button class="button button-primary button-wide" type="submit">Verify and sign in</button>
      </form>
      <form method="post" action="/admin/login.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="cancel_two_factor">
        <button class="button button-secondary button-wide" type="submit">Use a different account</button>
      </form>
    <?php else: ?>
      <form method="post" action="/admin/login.php">
        <?= csrf_field() ?>
        <label for="email">Email address</label>
        <input id="email" name="email" type="email" autocomplete="username" maxlength="254" required>
        <label for="password">Password</label>
        <div class="password-field">
          <input id="password" name="password" type="password" autocomplete="current-password" maxlength="128" required>
          <button class="password-toggle" type="button" aria-label="Show password" aria-controls="password">
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Zm7-1a3 3 0 1 0 6 2 3 3 0 0 0-6-2Z" fill="none" stroke="currentColor" stroke-width="2"/>
              <path data-eye-slash d="m4 4 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" hidden/>
            </svg>
            <span data-toggle-label>Show</span>
          </button>
        </div>
        <button class="button button-primary button-wide" type="submit">Sign in</button>
      </form>
    <?php endif; ?>
    <p><a href="/admin/reset-password.php">Have a one-time reset code?</a></p>
  </main>
  <script src="/assets/js/login.js" defer></script>
</body>
</html>
