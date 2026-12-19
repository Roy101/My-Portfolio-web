<?php
/**
 * ONE-TIME admin setup. Visit https://palashroy.me/create-admin.php once,
 * set your username + password in the form, submit. It then DELETES ITSELF.
 * It refuses to run if an admin already exists (so it can't be used to hijack the login).
 * When config.php has a 'setup_token' (16+ characters), the form also asks for it, so nobody else can
 * take the account while the admin table is empty (for example during a password reset, see SECURITY.md).
 */
declare(strict_types=1);
require __DIR__ . '/api/db.php';

session_set_cookie_params(['secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

$msg = '';
$cfg = config();
$token = is_string($cfg['setup_token'] ?? null) ? trim($cfg['setup_token']) : '';
if ($token !== '' && strlen($token) < 16) exit('The setup_token in config.php is too short. Use at least 16 characters, then reload.');
try {
    $count = (int) db()->query("SELECT COUNT(*) c FROM admin_users")->fetch()['c'];
} catch (Throwable $e) {
    exit('Database not reachable yet. Finish the phpMyAdmin import and config.php first, then reload.');
}
if ($count > 0) {
    @unlink(__FILE__);
    exit('An admin account already exists. This setup file is now disabled — delete create-admin.php if it is still on the server.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        exit('Bad token — reload the page.');
    }
    $user = trim($_POST['username'] ?? '');
    $pass = (string) ($_POST['password'] ?? '');
    if ($token !== '' && !hash_equals($token, (string)($_POST['setup_token'] ?? ''))) {
        $msg = 'The setup token is not right. It is the setup_token value in config.php.';
    } elseif (strlen($user) < 3 || strlen($pass) < 10) {
        $msg = 'Username must be 3+ chars and password 10+ chars.';
    } else {
        $hash = password_hash($pass, PASSWORD_DEFAULT);
        // Only while the table is still empty, checked in the same statement as the insert.
        try {
            $st = db()->prepare("INSERT INTO admin_users (username, password_hash) SELECT ?, ? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM admin_users)");
            $st->execute([$user, $hash]);
            $made = $st->rowCount() === 1;
        } catch (Throwable $e) {
            // A database problem is not "an admin exists": keep this file so the owner can try again.
            exit('The database could not be reached or written, so nothing was created. Check api/config.php and that the admin_users table exists (see SETUP.md), then reload this page.');
        }
        @unlink(__FILE__); // remove this provisioner
        exit($made ? 'Admin created. You can now log in at /admin. (This setup file has deleted itself.)'
            : 'An admin account already exists, so nothing was created. This setup file is now disabled.');
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>One-time admin setup</title>
<style>body{font-family:system-ui,sans-serif;background:#0c0d16;color:#e8e8ef;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0}
form{background:#181a22;border:1px solid #2d324b;padding:32px;border-radius:12px;width:320px}
h1{font-size:18px;margin:0 0 16px}input{width:100%;box-sizing:border-box;padding:10px;margin-bottom:12px;background:#0c0d16;border:1px solid #2d324b;border-radius:8px;color:#fff}
button{width:100%;padding:11px;background:linear-gradient(90deg,#35c7ff,#ff4081);border:0;border-radius:8px;color:#fff;font-weight:600;cursor:pointer}
.msg{color:#ff6b6b;font-size:13px;margin-bottom:12px}</style></head><body>
<form method="post">
  <h1>Create your admin login</h1>
  <?php if ($msg): ?><div class="msg"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
  <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
  <input name="username" placeholder="Username (3+ chars)" required autofocus>
  <input name="password" type="password" placeholder="Password (10+ chars)" required>
  <?php if ($token !== ''): ?><input name="setup_token" type="password" placeholder="Setup token (from config.php)" autocomplete="off" required><?php endif; ?>
  <button type="submit">Create admin</button>
</form></body></html>
