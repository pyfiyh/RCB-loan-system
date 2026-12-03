<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/classes/NotificationService.php';

$message = null;
$devPreview = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf($_POST['csrf_token'] ?? null);

    $email = trim($_POST['email'] ?? '');
    $db = Database::getConnection();

    $stmt = $db->prepare('SELECT id, email FROM users WHERE email = :email AND is_active = 1');
    $stmt->execute(['email' => $email]);
    $user = $stmt->fetch();

    // Always show the same message whether or not the email exists,
    // so this form can't be used to enumerate staff accounts.
    $message = 'If that email address is on file, a reset link has been sent.';

    if ($user) {
        $token = bin2hex(random_bytes(32));
        $db->prepare(
            'INSERT INTO password_resets (user_id, token_hash, expires_at)
             VALUES (:uid, :hash, DATE_ADD(NOW(), INTERVAL 30 MINUTE))'
        )->execute(['uid' => $user['id'], 'hash' => hash('sha256', $token)]);

        $resetLink = sprintf(
            '%s://%s%s?token=%s',
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http',
            $_SERVER['HTTP_HOST'],
            str_replace('forgot_password.php', 'reset_password.php', $_SERVER['PHP_SELF']),
            $token
        );

        $notifier = new NotificationService($db);
        $devPreview = $notifier->sendPasswordResetEmail((int) $user['id'], $user['email'], $resetLink);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Forgot Password — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
  <div class="centered-page">
  <div class="container-narrow">
  <div class="auth-card">
    <h1 class="font-semibold" style="font-size:16px; margin:0 0 4px;">Reset your password</h1>
    <p class="text-muted text-sm mb-4">Enter the email address on your staff account.</p>

    <?php if ($message): ?>
      <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <?php if ($devPreview): ?>
      <div class="alert alert-warning" style="word-break: break-word;">
        <p class="font-medium" style="margin:0 0 4px;">Development mode — no SMTP configured</p>
        <p style="margin:0;"><?= htmlspecialchars($devPreview) ?></p>
      </div>
    <?php endif; ?>

    <form method="POST">
      <?= csrfField() ?>
      <div class="field">
        <label class="label">Email address</label>
        <input type="email" name="email" required autofocus class="input">
      </div>
      <button type="submit" class="btn btn-primary btn-block">Send Reset Link</button>
    </form>

    <div class="auth-footer">
      <a href="login.php" class="text-xs text-faint">Back to sign in</a>
    </div>
  </div>
  </div>
  </div>
</body>
</html>
