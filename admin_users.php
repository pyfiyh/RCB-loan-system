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
<title>Staff Accounts — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>

  <header class="app-header">
    <div class="container">
      <a href="index.php" class="brand-link">
        <div class="app-logo">RCB</div>
        <h1>Staff Accounts</h1>
      </a>
      <div class="header-right">
        <a href="settings.php" class="btn-signout">Settings</a>
        <a href="index.php" class="btn-signout">← Dashboard</a>
      </div>
    </div>
  </header>

  <div id="toast" class="toast hidden"></div>

  <main class="container" style="padding-top:24px; padding-bottom:24px;">

    <div class="flex-between mb-3">
      <h2 class="font-semibold" style="font-size:16px;">All Staff Accounts</h2>
      <button id="new-user-btn" class="btn btn-primary btn-sm">+ New Account</button>
    </div>

    <div class="card-flat table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>Staff ID</th><th>Name</th><th>Username</th><th>Role</th><th>Branch</th><th>Status</th><th></th>
          </tr>
        </thead>
        <tbody id="user-rows"></tbody>
      </table>
    </div>
  </main>

  <!-- ============================== CREATE/EDIT MODAL ============================== -->
  <div id="user-modal" class="modal-overlay hidden">
    <div class="modal-box" style="max-width:520px;">
      <div class="modal-header">
        <h3 class="font-semibold" id="user-modal-title" style="margin:0;">New Account</h3>
        <button class="modal-close" id="user-modal-close">&times;</button>
      </div>
      <div class="modal-body">
        <form id="user-form">
          <input type="hidden" name="id" id="form-user-id">

          <div class="grid grid-2">
            <div class="field">
              <label class="label">Staff ID</label>
              <input type="text" name="staff_id" id="form-staff-id" required class="input">
            </div>
            <div class="field">
              <label class="label">Username</label>
              <input type="text" name="username" id="form-username" required class="input">
            </div>
          </div>

          <div class="field">
            <label class="label">Full Name</label>
            <input type="text" name="full_name" required class="input">
          </div>

          <div class="grid grid-2">
            <div class="field">
              <label class="label">Email</label>
              <input type="email" name="email" required class="input">
            </div>
            <div class="field">
              <label class="label">Phone Number</label>
              <input type="text" name="phone_number" class="input">
            </div>
          </div>

          <div class="grid grid-2">
            <div class="field">
              <label class="label">Role</label>
              <select name="role" id="form-role" required class="input">
                <option value="BRANCH_CREDIT_OFFICER">Branch Credit Officer</option>
                <option value="BRANCH_MANAGER">Branch Manager</option>
                <option value="HO_CREDIT_OFFICER">HO Credit Officer</option>
                <option value="RISK_COMPLIANCE">Risk &amp; Compliance</option>
                <option value="CEO">CEO</option>
                <option value="BOARD_OF_DIRECTORS">Board of Directors</option>
                <option value="SYSTEM_ADMIN">System Admin</option>
              </select>
            </div>
            <div class="field" id="branch-field">
              <label class="label">Branch Name</label>
              <input type="text" name="branch_name" id="form-branch" class="input" placeholder="e.g. Kumasi Branch">
            </div>
          </div>

          <div class="field" id="password-field">
            <label class="label">Password</label>
            <input type="password" name="password" id="form-password" minlength="10" class="input">
            <p class="text-xs text-faint mt-1">At least 10 characters.</p>
          </div>

          <button type="submit" id="user-form-submit" class="btn btn-primary btn-block">Create Account</button>
        </form>
      </div>
    </div>
  </div>

  <!-- ============================== RESET PASSWORD MODAL ============================== -->
  <div id="reset-modal" class="modal-overlay hidden">
    <div class="modal-box" style="max-width:420px;">
      <div class="modal-header">
        <h3 class="font-semibold" style="margin:0;">Reset Password</h3>
        <button class="modal-close" id="reset-modal-close">&times;</button>
      </div>
      <div class="modal-body">
        <p class="text-sm text-muted mb-3" id="reset-modal-name"></p>
        <form id="reset-form">
          <input type="hidden" id="reset-user-id">
          <div class="field">
            <label class="label">New Password</label>
            <input type="password" id="reset-password" minlength="10" required class="input">
            <p class="text-xs text-faint mt-1">At least 10 characters. Share it with the staff member securely — this does not email them.</p>
          </div>
          <button type="submit" class="btn btn-primary btn-block">Set New Password</button>
        </form>
      </div>
    </div>
  </div>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;
const CURRENT_USER_ID = <?= json_encode((int) $user['id']) ?>;
const BRANCH_ROLES = ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER'];
const ROLE_LABELS = {
  BRANCH_CREDIT_OFFICER: 'Branch Credit Officer', BRANCH_MANAGER: 'Branch Manager',
  HO_CREDIT_OFFICER: 'HO Credit Officer', RISK_COMPLIANCE: 'Risk & Compliance',
  CEO: 'CEO', BOARD_OF_DIRECTORS: 'Board of Directors', SYSTEM_ADMIN: 'System Admin',
};

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str ?? '';
  return div.innerHTML;
}
function showToast(ok, msg) {
  const toast = document.getElementById('toast');
  toast.textContent = msg;
  toast.className = 'toast ' + (ok ? 'toast-success' : 'toast-error');
  setTimeout(() => { toast.className = 'toast hidden'; }, 3500);
}
async function api(action, params = {}) {
  const body = new URLSearchParams({ action, csrf_token: CSRF_TOKEN, ...params });
  const res = await fetch('api/process_admin.php', { method: 'POST', body });
  return res.json();
}

// ---------------------------------------------------------------- directory
async function loadUsers() {
  const res = await fetch('api/process_admin.php?action=list_users');
  const json = await res.json();
  if (!json.success) { showToast(false, json.message); return; }

  document.getElementById('user-rows').innerHTML = json.data.users.map(u => {
    const isLocked = u.locked_until && new Date(u.locked_until.replace(' ', 'T')) > new Date();
    let statusBadge = u.is_active == 1 ? '<span class="badge badge-green">Active</span>' : '<span class="badge badge-red">Deactivated</span>';
    if (isLocked) statusBadge += ' <span class="badge badge-amber">Locked</span>';

    const isSelf = u.id == CURRENT_USER_ID;
    const toggleBtn = isSelf ? '' : (u.is_active == 1
      ? `<button class="btn-ghost text-xs deactivate-btn" data-id="${u.id}" data-name="${escapeHtml(u.full_name)}">Deactivate</button>`
      : `<button class="btn-ghost text-xs activate-btn" data-id="${u.id}">Activate</button>`);
    const unlockBtn = isLocked ? `<button class="btn-ghost text-xs unlock-btn" data-id="${u.id}">Unlock</button>` : '';

    return `
      <tr>
        <td class="mono text-xs">${escapeHtml(u.staff_id)}</td>
        <td class="font-medium">${escapeHtml(u.full_name)}</td>
        <td class="text-muted">${escapeHtml(u.username)}</td>
        <td>${escapeHtml(ROLE_LABELS[u.role] || u.role)}</td>
        <td class="text-muted">${escapeHtml(u.branch_name || '—')}</td>
        <td>${statusBadge}</td>
        <td class="text-right">
          <button class="btn-ghost text-xs edit-btn" data-user='${JSON.stringify(u).replace(/'/g, "&#39;")}'>Edit</button>
          <button class="btn-ghost text-xs reset-btn" data-id="${u.id}" data-name="${escapeHtml(u.full_name)}">Reset Password</button>
          ${unlockBtn}
          ${toggleBtn}
        </td>
      </tr>
    `;
  }).join('');

  document.querySelectorAll('.edit-btn').forEach(btn => btn.addEventListener('click', () => openEdit(JSON.parse(btn.dataset.user))));
  document.querySelectorAll('.reset-btn').forEach(btn => btn.addEventListener('click', () => openReset(btn.dataset.id, btn.dataset.name)));
  document.querySelectorAll('.deactivate-btn').forEach(btn => btn.addEventListener('click', () => {
    if (confirm(`Deactivate ${btn.dataset.name}'s account? They will no longer be able to sign in.`)) {
      setActive(btn.dataset.id, false);
    }
  }));
  document.querySelectorAll('.activate-btn').forEach(btn => btn.addEventListener('click', () => setActive(btn.dataset.id, true)));
  document.querySelectorAll('.unlock-btn').forEach(btn => btn.addEventListener('click', () => unlockAccount(btn.dataset.id)));
}

async function setActive(id, active) {
  const json = await api('set_active', { id, active: active ? '1' : '0' });
  showToast(json.success, json.message);
  if (json.success) loadUsers();
}
async function unlockAccount(id) {
  const json = await api('unlock_account', { id });
  showToast(json.success, json.message);
  if (json.success) loadUsers();
}

// ---------------------------------------------------------------- branch field visibility
function toggleBranchField() {
  const role = document.getElementById('form-role').value;
  document.getElementById('branch-field').style.display = BRANCH_ROLES.includes(role) ? '' : 'none';
}
document.getElementById('form-role').addEventListener('change', toggleBranchField);

// ---------------------------------------------------------------- create/edit modal
const userModal = document.getElementById('user-modal');
const userForm = document.getElementById('user-form');

function openCreate() {
  userForm.reset();
  document.getElementById('form-user-id').value = '';
  document.getElementById('user-modal-title').textContent = 'New Account';
  document.getElementById('user-form-submit').textContent = 'Create Account';
  document.getElementById('form-staff-id').disabled = false;
  document.getElementById('form-username').disabled = false;
  document.getElementById('password-field').classList.remove('hidden');
  document.getElementById('form-password').required = true;
  toggleBranchField();
  userModal.classList.remove('hidden');
}

function openEdit(u) {
  userForm.reset();
  document.getElementById('form-user-id').value = u.id;
  document.getElementById('user-modal-title').textContent = 'Edit Account';
  document.getElementById('user-form-submit').textContent = 'Save Changes';
  document.getElementById('form-staff-id').value = u.staff_id;
  document.getElementById('form-staff-id').disabled = true;
  document.getElementById('form-username').value = u.username;
  document.getElementById('form-username').disabled = true;
  userForm.full_name.value = u.full_name;
  userForm.email.value = u.email;
  userForm.phone_number.value = u.phone_number || '';
  document.getElementById('form-role').value = u.role;
  document.getElementById('form-branch').value = u.branch_name || '';
  document.getElementById('password-field').classList.add('hidden');
  document.getElementById('form-password').required = false;
  toggleBranchField();
  userModal.classList.remove('hidden');
}

document.getElementById('new-user-btn').addEventListener('click', openCreate);
document.getElementById('user-modal-close').addEventListener('click', () => userModal.classList.add('hidden'));
userModal.addEventListener('click', (e) => { if (e.target === userModal) userModal.classList.add('hidden'); });

userForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const id = document.getElementById('form-user-id').value;
  const btn = document.getElementById('user-form-submit');
  btn.disabled = true;

  const params = Object.fromEntries(new FormData(userForm));
  const json = await api(id ? 'update_user' : 'create_user', params);
  btn.disabled = false;
  showToast(json.success, json.message);
  if (json.success) {
    userModal.classList.add('hidden');
    loadUsers();
  }
});

// ---------------------------------------------------------------- reset password modal
const resetModal = document.getElementById('reset-modal');
const resetForm = document.getElementById('reset-form');

function openReset(id, name) {
  resetForm.reset();
  document.getElementById('reset-user-id').value = id;
  document.getElementById('reset-modal-name').textContent = `Setting a new password for ${name}.`;
  resetModal.classList.remove('hidden');
}
document.getElementById('reset-modal-close').addEventListener('click', () => resetModal.classList.add('hidden'));
resetModal.addEventListener('click', (e) => { if (e.target === resetModal) resetModal.classList.add('hidden'); });

resetForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const id = document.getElementById('reset-user-id').value;
  const password = document.getElementById('reset-password').value;
  const json = await api('reset_password', { id, password });
  showToast(json.success, json.message);
  if (json.success) resetModal.classList.add('hidden');
});

loadUsers();
</script>
</body>
</html>
