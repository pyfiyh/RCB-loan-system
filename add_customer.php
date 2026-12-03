<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}
if ($user['role'] !== 'BRANCH_CREDIT_OFFICER') {
    header('Location: index.php');
    exit;
}

$returnTo = ($_GET['return_to'] ?? '') === 'loan_form' ? 'loan_form' : 'directory';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Quick Add Customer — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>

  <header class="app-header">
    <div class="container">
      <a href="index.php" class="brand-link">
        <div class="app-logo">RCB</div>
        <h1>Quick Add Customer</h1>
      </a>
      <a href="<?= $returnTo === 'loan_form' ? 'index.php?tab=new' : 'customers.php' ?>" class="btn-signout">← Back</a>
    </div>
  </header>

  <div id="toast" class="toast hidden"></div>

  <main class="container-sm" style="padding-top:24px; padding-bottom:24px;">
    <?php if ($returnTo === 'loan_form'): ?>
    <p class="text-sm text-muted mb-3">Add the essentials now — you'll be sent straight back to the loan application with this customer selected. Full KYC details (Ghana Post address, date of birth, next of kin) can be completed later from the Customers page.</p>
    <?php endif; ?>

    <form id="quick-customer-form" class="card">
      <div class="field">
        <label class="label">Full Name</label>
        <input type="text" name="full_name" required class="input">
      </div>
      <div class="field">
        <label class="label">Ghana Card PIN</label>
        <input type="text" name="ghana_card_pin" placeholder="GHA-123456789-0" required
               pattern="GHA-\d{9}-\d" title="Format: GHA-123456789-0" class="input mono">
      </div>
      <div class="grid grid-2">
        <div class="field">
          <label class="label">Phone Number</label>
          <input type="text" name="phone_number" required class="input">
        </div>
        <div class="field">
          <label class="label">Monthly Income (GHS)</label>
          <input type="number" step="0.01" name="monthly_income" class="input">
        </div>
      </div>
      <div class="field">
        <label class="label">Residential Address</label>
        <textarea name="residential_address" required rows="2" class="input"></textarea>
      </div>
      <div class="field">
        <label class="label">Ghana Post Digital Address (optional for now)</label>
        <input type="text" name="ghana_post_address" placeholder="CC-123-4567"
               pattern="[A-Za-z]{2}-\d{3}-\d{4}" title="Format: CC-123-4567" class="input mono">
      </div>

      <button type="submit" id="quick-submit-btn" class="btn btn-primary btn-block">Create &amp; Continue</button>
    </form>
  </main>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;
const RETURN_TO = <?= json_encode($returnTo) ?>;

function showToast(ok, msg) {
  const toast = document.getElementById('toast');
  toast.textContent = msg;
  toast.className = 'toast ' + (ok ? 'toast-success' : 'toast-error');
  setTimeout(() => { toast.className = 'toast hidden'; }, 3500);
}

document.getElementById('quick-customer-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const form = e.target;
  const btn = document.getElementById('quick-submit-btn');
  btn.disabled = true;

  const body = new URLSearchParams(new FormData(form));
  body.append('action', 'create_customer');
  body.append('csrf_token', CSRF_TOKEN);
  // Fields the full intake form has that this quick form doesn't - leave blank, editable later.
  body.append('date_of_birth', '');
  body.append('gender', '');

  const res = await fetch('api/process_loan.php', { method: 'POST', body });
  const json = await res.json();
  btn.disabled = false;
  showToast(json.success, json.message);

  if (json.success) {
    if (RETURN_TO === 'loan_form') {
      window.location.href = 'index.php?tab=new&customer_id=' + json.data.customer.id;
    } else {
      window.location.href = 'customers.php';
    }
  }
});
</script>
</body>
</html>
