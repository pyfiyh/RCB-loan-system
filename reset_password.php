<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/db.php';

$db = Database::getConnection();
$token = $_GET['token'] ?? $_POST['token'] ?? '';
$error = null;
$success = false;

function findValidReset(PDO $db, string $token): ?array
{
    if ($token === '') {
        return null;
    }
    $stmt = $db->prepare(
        'SELECT pr.id, pr.user_id, pr.expires_at, pr.used_at
         FROM password_resets pr WHERE pr.token_hash = :hash
         ORDER BY pr.id DESC LIMIT 1'
    );
    $stmt->execute(['hash' => hash('sha256', $token)]);
    $reset = $stmt->fetch();
    if (!$reset || $reset['used_at'] || strtotime($reset['expires_at']) < time()) {
        return null;
    }
    return $reset;
}

$reset = findValidReset($db, $token);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf($_POST['csrf_token'] ?? null);

    if (!$reset) {
        $error = 'This reset link is invalid or has expired. Please request a new one.';
    } else {
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if (strlen($password) < 10) {
            $error = 'Password must be at least 10 characters long.';
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $db->beginTransaction();
            $db->prepare('UPDATE users SET password_hash = :hash, failed_login_attempts = 0, locked_until = NULL WHERE id = :id')
               ->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => $reset['user_id']]);
            $db->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = :id')
               ->execute(['id' => $reset['id']]);
            $db->commit();
            $success = true;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Reset Password — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
  <div class="centered-page">
  <div class="container-narrow">
  <div class="auth-card">
    <h1 class="font-semibold" style="font-size:16px; margin:0 0 16px;">Set a new password</h1>

    <?php if ($success): ?>
      <div class="alert alert-success">Your password has been updated.</div>
      <a href="login.php" class="btn btn-primary btn-block" style="text-decoration:none;">Continue to Sign In</a>
    <?php elseif (!$reset): ?>
      <div class="alert alert-error"><?= htmlspecialchars($error ?? 'This reset link is invalid or has expired.') ?></div>
      <a href="forgot_password.php" class="text-xs">Request a new link</a>
    <?php else: ?>
      <?php if ($error): ?>
        <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
      <?php endif; ?>
      <form method="POST">
        <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
        <?= csrfField() ?>
        <div class="field">
          <label class="label">New password</label>
          <input type="password" name="password" minlength="10" required class="input">
          <p class="text-xs text-faint mt-1">At least 10 characters.</p>
        </div>
        <div class="field">
          <label class="label">Confirm new password</label>
          <input type="password" name="confirm_password" minlength="10" required class="input">
        </div>
        <button type="submit" class="btn btn-primary btn-block">Update Password</button>
      </form>
    <?php endif; ?>
  </div>
  </div>
  </div>
</body>
</html>
