<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}
$isOriginator = $user['role'] === 'BRANCH_CREDIT_OFFICER';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Customers — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>

  <header class="app-header">
    <div class="container">
      <a href="index.php" class="brand-link">
        <div class="app-logo">RCB</div>
        <h1>Customers</h1>
      </a>
      <div class="header-right">
        <?php if ($isOriginator): ?>
        <a href="import_customers.php" class="btn-signout">⬆ Bulk Import</a>
        <?php endif; ?>
        <a href="index.php" class="btn-signout">← Dashboard</a>
      </div>
    </div>
  </header>

  <div id="toast" class="toast hidden"></div>

  <main class="container grid grid-lg-3" style="padding-top:24px; padding-bottom:24px;">

    <?php if ($isOriginator): ?>
    <!-- Intake form -->
    <section>
      <h2 class="font-semibold mb-3" style="font-size:16px;">New Customer (KYC Intake)</h2>
      <form id="customer-form" class="card">
        <div class="field">
          <label class="label">Full Name</label>
          <input type="text" name="full_name" required class="input">
        </div>
        <div class="grid grid-2">
          <div class="field">
            <label class="label">Date of Birth</label>
            <input type="date" name="date_of_birth" required class="input">
          </div>
          <div class="field">
            <label class="label">Gender</label>
            <select name="gender" required class="input">
              <option value="">Select…</option>
              <option value="MALE">Male</option>
              <option value="FEMALE">Female</option>
            </select>
          </div>
        </div>
        <div class="field">
          <label class="label">Ghana Card PIN</label>
          <input type="text" name="ghana_card_pin" placeholder="GHA-123456789-0" required
                 pattern="GHA-\d{9}-\d" title="Format: GHA-123456789-0" class="input mono">
        </div>
        <div class="field">
          <label class="label">Ghana Post Digital Address</label>
          <input type="text" name="ghana_post_address" placeholder="CC-123-4567" required
                 pattern="[A-Za-z]{2}-\d{3}-\d{4}" title="Format: CC-123-4567" class="input mono">
        </div>
        <div class="grid grid-2">
          <div class="field">
            <label class="label">Phone Number</label>
            <input type="text" name="phone_number" required class="input">
          </div>
          <div class="field">
            <label class="label">Email (optional)</label>
            <input type="email" name="email" class="input">
          </div>
        </div>
        <div class="field">
          <label class="label">Residential Address</label>
          <textarea name="residential_address" required rows="2" class="input"></textarea>
        </div>
        <div class="grid grid-2">
          <div class="field">
            <label class="label">Occupation</label>
            <input type="text" name="occupation" class="input">
          </div>
          <div class="field">
            <label class="label">Monthly Income (GHS)</label>
            <input type="number" step="0.01" name="monthly_income" class="input">
          </div>
        </div>
        <div class="grid grid-2">
          <div class="field">
            <label class="label">Next of Kin Name</label>
            <input type="text" name="next_of_kin_name" class="input">
          </div>
          <div class="field">
            <label class="label">Next of Kin Phone</label>
            <input type="text" name="next_of_kin_phone" class="input">
          </div>
        </div>

        <button type="submit" id="save-customer-btn" class="btn btn-primary btn-block">Create Customer</button>
      </form>

      <div id="doc-upload-box" class="card mt-3 hidden">
        <p class="text-sm font-medium mb-2">Attach Ghana Card scan for <span id="doc-upload-name"></span> (optional)</p>
        <input type="file" id="doc-upload-input" accept=".jpg,.jpeg,.png,.pdf" class="text-sm">
        <p class="text-xs text-faint mt-1">JPG, PNG, or PDF, up to 5MB.</p>
      </div>
    </section>
    <?php endif; ?>

    <!-- Directory -->
    <section>
      <h2 class="font-semibold mb-3" style="font-size:16px;">Customer Directory</h2>
      <div class="card-flat table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Code</th><th>Name</th><th>Ghana Card</th><th>Phone</th><th>Branch</th>
            </tr>
          </thead>
          <tbody id="customer-rows"></tbody>
        </table>
        <p id="customer-empty" class="empty-state hidden">No customers on file yet.</p>
      </div>
    </section>
  </main>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;
let lastCreatedCustomer = null;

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

async function loadCustomers() {
  const res = await fetch('api/process_loan.php?action=list_customers');
  const json = await res.json();
  const rows = document.getElementById('customer-rows');
  const empty = document.getElementById('customer-empty');
  if (!json.success || json.data.customers.length === 0) {
    empty.classList.remove('hidden');
    rows.innerHTML = '';
    return;
  }
  empty.classList.add('hidden');
  rows.innerHTML = json.data.customers.map(c => `
    <tr>
      <td class="font-medium">${escapeHtml(c.customer_code)}</td>
      <td>${escapeHtml(c.full_name)}</td>
      <td class="mono text-xs text-muted">${escapeHtml(c.ghana_card_pin)}</td>
      <td class="text-muted">${escapeHtml(c.phone_number)}</td>
      <td class="text-muted">${escapeHtml(c.branch_name)}</td>
    </tr>
  `).join('');
}

const form = document.getElementById('customer-form');
if (form) {
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('save-customer-btn');
    btn.disabled = true;
    btn.textContent = 'Saving…';

    const body = new URLSearchParams(new FormData(form));
    body.append('action', 'create_customer');
    body.append('csrf_token', CSRF_TOKEN);

    const res = await fetch('api/process_loan.php', { method: 'POST', body });
    const json = await res.json();
    btn.disabled = false;
    btn.textContent = 'Create Customer';
    showToast(json.success, json.message);

    if (json.success) {
      lastCreatedCustomer = json.data.customer;
      form.reset();
      loadCustomers();
      document.getElementById('doc-upload-box').classList.remove('hidden');
      document.getElementById('doc-upload-name').textContent = lastCreatedCustomer.full_name;
    }
  });

  document.getElementById('doc-upload-input').addEventListener('change', async (e) => {
    const file = e.target.files[0];
    if (!file || !lastCreatedCustomer) return;
    const body = new FormData();
    body.append('action', 'upload_document');
    body.append('csrf_token', CSRF_TOKEN);
    body.append('owner_type', 'CUSTOMER');
    body.append('owner_id', lastCreatedCustomer.id);
    body.append('doc_type', 'GHANA_CARD');
    body.append('file', file);
    const res = await fetch('api/process_loan.php', { method: 'POST', body });
    const json = await res.json();
    showToast(json.success, json.success ? 'Document attached.' : json.message);
  });
}

loadCustomers();
</script>
</body>
</html>
