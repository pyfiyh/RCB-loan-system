<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Notifications — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>

  <header class="app-header">
    <div class="container">
      <a href="index.php" class="brand-link">
        <div class="app-logo">RCB</div>
        <h1>Notifications</h1>
      </a>
      <a href="index.php" class="btn-signout">← Dashboard</a>
    </div>
  </header>

  <main class="container-sm" style="padding-top:24px; padding-bottom:24px;">
    <p class="text-xs text-faint mb-3">
      Simulated inbox — in production these are also dispatched by email/SMS via
      <code>NotificationService</code>. No live gateway is configured in this build.
    </p>

    <div id="notif-list"></div>
    <p id="notif-empty" class="empty-state hidden">No notifications yet.</p>
  </main>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str ?? '';
  return div.innerHTML;
}

function formatDateTime(v) {
  return v ? new Date(v.replace(' ', 'T')).toLocaleString('en-GB') : '';
}

function channelClass(channel) {
  if (channel === 'EMAIL') return 'color:#2563eb;';
  if (channel === 'SMS') return 'color:#7c3aed;';
  return 'color:#64748b;';
}

async function loadNotifications() {
  const res = await fetch('api/process_loan.php?action=get_notifications');
  const json = await res.json();
  const list = document.getElementById('notif-list');
  const empty = document.getElementById('notif-empty');

  if (!json.success || json.data.notifications.length === 0) {
    empty.classList.remove('hidden');
    return;
  }

  list.innerHTML = json.data.notifications.map(n => `
    <div class="card mb-2" style="${n.is_read == 0 ? 'border-left:4px solid var(--emerald-600);' : ''}">
      <div class="flex-between mb-1">
        <span class="text-xs font-medium" style="text-transform:uppercase; letter-spacing:.03em; ${channelClass(n.channel)}">${escapeHtml(n.channel)}</span>
        <span class="text-xs text-faint">${formatDateTime(n.created_at)}</span>
      </div>
      <p class="font-medium" style="margin:0; font-size:14px;">${escapeHtml(n.subject)}</p>
      <p class="text-sm text-muted mt-1" style="margin-top:4px;">${escapeHtml(n.message)}</p>
    </div>
  `).join('');

  await fetch('api/process_loan.php', {
    method: 'POST',
    body: new URLSearchParams({ action: 'mark_notifications_read', csrf_token: CSRF_TOKEN }),
  });
}

loadNotifications();
</script>
</body>
</html>
