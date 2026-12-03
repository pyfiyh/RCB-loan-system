<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}
if ($user['role'] !== 'SYSTEM_ADMIN') {
    header('Location: index.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Settings — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>

  <header class="app-header">
    <div class="container">
      <a href="index.php" class="brand-link">
        <div class="app-logo">RCB</div>
        <h1>System Settings</h1>
      </a>
      <div class="header-right">
        <a href="admin_users.php" class="btn-signout">Staff Accounts</a>
        <a href="index.php" class="btn-signout">← Dashboard</a>
      </div>
    </div>
  </header>

  <div id="toast" class="toast hidden"></div>

  <main class="container-sm" style="padding-top:24px; padding-bottom:24px;">
    <h2 class="font-semibold mb-1" style="font-size:16px;">Repayment &amp; Penalty Configuration</h2>
    <p class="text-sm text-muted mb-3">
      These two values drive the overdue logic across the whole system — when an
      unpaid installment becomes OVERDUE, and how large a penalty gets applied. No
      code changes needed to adjust them.
    </p>

    <form id="settings-form" class="card">
      <div class="field">
        <label class="label">Grace Period (days)</label>
        <input type="number" id="grace-period" name="grace_period_days" min="0" max="90" required class="input">
        <p class="text-xs text-faint mt-1">Days after an installment's due date before it's marked overdue.</p>
      </div>
      <div class="field">
        <label class="label">Overdue Penalty Rate (%)</label>
        <input type="number" id="penalty-rate" name="overdue_penalty_rate_percent" min="0" max="100" step="0.01" required class="input">
        <p class="text-xs text-faint mt-1">Applied once to an installment's amount due, the day it first goes overdue.</p>
      </div>
      <button type="submit" id="settings-submit" class="btn btn-primary btn-block">Save Settings</button>
    </form>
  </main>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;

function showToast(ok, msg) {
  const toast = document.getElementById('toast');
  toast.textContent = msg;
  toast.className = 'toast ' + (ok ? 'toast-success' : 'toast-error');
  setTimeout(() => { toast.className = 'toast hidden'; }, 3500);
}

async function loadSettings() {
  const res = await fetch('api/process_admin.php?action=get_settings');
  const json = await res.json();
  if (!json.success) { showToast(false, json.message); return; }
  document.getElementById('grace-period').value = json.data.settings.grace_period_days;
  document.getElementById('penalty-rate').value = json.data.settings.overdue_penalty_rate_percent;
}

document.getElementById('settings-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const btn = document.getElementById('settings-submit');
  btn.disabled = true;

  const body = new URLSearchParams({
    action: 'update_settings',
    csrf_token: CSRF_TOKEN,
    grace_period_days: document.getElementById('grace-period').value,
    overdue_penalty_rate_percent: document.getElementById('penalty-rate').value,
  });
  const res = await fetch('api/process_admin.php', { method: 'POST', body });
  const json = await res.json();
  btn.disabled = false;
  showToast(json.success, json.message);
});

loadSettings();
</script>
</body>
</html>
