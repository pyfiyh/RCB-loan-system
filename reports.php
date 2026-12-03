<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/classes/LoanWorkflow.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}

$workflow = new LoanWorkflow();
$filters = [];
if (in_array($user['role'], ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER'], true)) {
    $filters['branch_name'] = $user['branch_name'];
}
$filters['status'] = 'APPROVED';
$approvedLoans = $workflow->getLoansForReport($filters);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reports — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>

  <header class="app-header">
    <div class="container">
      <a href="index.php" class="brand-link">
        <div class="app-logo">RCB</div>
        <h1>Reports</h1>
      </a>
      <a href="index.php" class="btn-signout">← Dashboard</a>
    </div>
  </header>

  <main class="container-sm" style="padding-top:24px; padding-bottom:24px;">

    <section class="card mb-4">
      <h2 class="font-semibold" style="font-size:16px; margin:0 0 4px;">Portfolio Export</h2>
      <p class="text-muted text-sm mb-3">
        Download a CSV of <?= in_array($user['role'], ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER'], true) ? htmlspecialchars($user['branch_name']) . "'s" : 'the full' ?>
        loan book, optionally filtered by status.
      </p>
      <form method="GET" action="export_loans_csv.php" class="flex flex-wrap items-center gap-2">
        <div>
          <label class="label">Status</label>
          <select name="status" class="input">
            <option value="">All</option>
            <option value="PENDING">Pending</option>
            <option value="APPROVED">Approved</option>
            <option value="REJECTED">Rejected</option>
          </select>
        </div>
        <button type="submit" class="btn btn-primary" style="margin-top:20px;">⬇ Download CSV</button>
      </form>
    </section>

    <section>
      <h2 class="font-semibold mb-3" style="font-size:16px;">Approved Loans — Offer Letters</h2>
      <div class="card-flat table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Reference</th>
              <th>Customer</th>
              <th class="text-right">Principal (GHS)</th>
              <th>Branch</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($approvedLoans as $loan): ?>
            <tr>
              <td class="font-medium"><?= htmlspecialchars($loan['loan_reference']) ?></td>
              <td><?= htmlspecialchars($loan['customer_name']) ?></td>
              <td class="text-right mono"><?= number_format((float) $loan['principal_amount'], 2) ?></td>
              <td class="text-muted"><?= htmlspecialchars($loan['branch_name']) ?></td>
              <td class="text-right">
                <a href="index.php?loan_id=<?= (int) $loan['id'] ?>" class="text-xs font-medium">Manage / Record Payment</a>
                &nbsp;·&nbsp;
                <a href="offer_letter.php?loan_id=<?= (int) $loan['id'] ?>" target="_blank" class="text-xs font-medium">View Offer Letter</a>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php if (empty($approvedLoans)): ?>
          <p class="empty-state">No approved loans yet.</p>
        <?php endif; ?>
      </div>
    </section>
  </main>
</body>
</html>
