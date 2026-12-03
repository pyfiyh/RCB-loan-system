<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}
if (!in_array($user['role'], ['BRANCH_CREDIT_OFFICER', 'SYSTEM_ADMIN'], true)) {
    header('Location: customers.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Import Customers — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>

  <header class="app-header">
    <div class="container">
      <a href="customers.php" class="brand-link">
        <div class="app-logo">RCB</div>
        <h1>Bulk Customer Import</h1>
      </a>
      <a href="customers.php" class="btn-signout">← Customers</a>
    </div>
  </header>

  <div id="toast" class="toast hidden"></div>

  <main class="container-sm" style="padding-top:24px; padding-bottom:24px;">

    <div class="card mb-4">
      <h2 class="font-semibold mb-1" style="font-size:16px;">Upload a CSV</h2>
      <p class="text-sm text-muted mb-3">
        Expected columns: <strong>Full Name, Phone, Ghana Card / ID, Address,
        Employment Status, Net Monthly Income</strong>. Column order doesn't matter,
        as long as the header row uses these names. Rows with a Ghana Card / ID
        that already exists (in the file or in the system) are skipped, not overwritten.
      </p>
      <p class="text-sm mb-3">
        <a href="sample_customers_template.csv" download>⬇ Download sample CSV template</a>
      </p>

      <form id="import-form">
        <div class="field">
          <input type="file" name="csv_file" id="csv-file-input" accept=".csv" required class="input">
        </div>
        <button type="submit" id="import-submit-btn" class="btn btn-primary btn-block">Import Customers</button>
      </form>
    </div>

    <div id="results-card" class="card hidden">
      <h2 class="font-semibold mb-2" style="font-size:16px;">Import Summary</h2>
      <div class="grid grid-2 mb-3">
        <div class="detail-box">
          <p class="section-label">Imported</p>
          <p class="font-semibold" style="font-size:22px; color:var(--emerald-700); margin:0;" id="result-imported">0</p>
        </div>
        <div class="detail-box">
          <p class="section-label">Skipped</p>
          <p class="font-semibold" style="font-size:22px; color:var(--amber-600); margin:0;" id="result-skipped">0</p>
        </div>
      </div>
      <div id="result-errors"></div>
    </div>
  </main>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str ?? '';
  return div.innerHTML;
}
function showToast(ok, msg) {
  const toast = document.getElementById('toast');
  toast.textContent = msg;
  toast.className = 'toast ' + (ok ? 'toast-success' : 'toast-error');
  setTimeout(() => { toast.className = 'toast hidden'; }, 4000);
}

document.getElementById('import-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const fileInput = document.getElementById('csv-file-input');
  if (!fileInput.files.length) return;

  const btn = document.getElementById('import-submit-btn');
  btn.disabled = true;
  btn.textContent = 'Importing…';

  const body = new FormData();
  body.append('action', 'import_customers_csv');
  body.append('csrf_token', CSRF_TOKEN);
  body.append('csv_file', fileInput.files[0]);

  const res = await fetch('api/process_loan.php', { method: 'POST', body });
  const json = await res.json();
  btn.disabled = false;
  btn.textContent = 'Import Customers';
  showToast(json.success, json.message);

  if (json.success) {
    document.getElementById('results-card').classList.remove('hidden');
    document.getElementById('result-imported').textContent = json.data.imported;
    document.getElementById('result-skipped').textContent = json.data.skipped;
    const errorsBox = document.getElementById('result-errors');
    if (json.data.errors && json.data.errors.length > 0) {
      errorsBox.innerHTML = `
        <p class="section-label">Skipped Row Details</p>
        <ul style="margin:0; padding-left:18px; font-size:13px; color:var(--slate-500);">
          ${json.data.errors.map(err => `<li>${escapeHtml(err)}</li>`).join('')}
        </ul>
      `;
    } else {
      errorsBox.innerHTML = '';
    }
    fileInput.value = '';
  }
});
</script>
</body>
</html>
