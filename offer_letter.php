<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/classes/LoanWorkflow.php';
require_once __DIR__ . '/classes/AmortizationCalculator.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}

$loanId = (int) ($_GET['loan_id'] ?? 0);
$workflow = new LoanWorkflow();

try {
    $loan = $workflow->getLoanById($loanId);
} catch (Throwable $e) {
    http_response_code(404);
    die('Loan not found.');
}

if ($loan['status'] !== 'APPROVED') {
    http_response_code(403);
    die('An offer letter can only be generated for an approved loan.');
}

// Branch-level staff may only view letters for their own branch.
if (in_array($user['role'], ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER'], true) && $loan['branch_name'] !== $user['branch_name']) {
    http_response_code(403);
    die('You are not authorized to view this document.');
}

$schedule = AmortizationCalculator::schedule(
    (float) $loan['principal_amount'],
    (float) $loan['interest_rate'],
    (int) $loan['duration_months']
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Offer Letter — <?= htmlspecialchars($loan['loan_reference']) ?></title>
<style>
  body { font-family: Georgia, 'Times New Roman', serif; color: #1e293b; max-width: 780px; margin: 40px auto; line-height: 1.6; }
  .letterhead { display: flex; align-items: center; gap: 16px; border-bottom: 3px solid #065f46; padding-bottom: 16px; margin-bottom: 24px; }
  .logo { width: 56px; height: 56px; border-radius: 10px; background: #065f46; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: bold; font-family: Arial, sans-serif; }
  h1 { font-size: 20px; margin: 0; }
  .muted { color: #64748b; font-size: 13px; }
  table { width: 100%; border-collapse: collapse; margin: 16px 0; font-family: Arial, sans-serif; font-size: 13px; }
  th, td { border: 1px solid #e2e8f0; padding: 6px 10px; text-align: right; }
  th:first-child, td:first-child { text-align: left; }
  thead { background: #f8fafc; }
  .terms td:first-child { font-weight: bold; width: 220px; }
  .print-bar { text-align: right; margin-bottom: 16px; }
  .signature { margin-top: 50px; display: flex; justify-content: space-between; font-family: Arial, sans-serif; font-size: 13px; }
  .signature div { width: 45%; border-top: 1px solid #334155; padding-top: 6px; }
  @media print { .print-bar { display: none; } body { margin: 0; } }
</style>
</head>
<body>
  <div class="print-bar">
    <button onclick="window.print()" style="font-family: Arial, sans-serif; background:#065f46; color:#fff; border:none; padding:8px 16px; border-radius:8px; cursor:pointer;">
      🖨 Print / Save as PDF
    </button>
  </div>

  <div class="letterhead">
    <div class="logo">RCB</div>
    <div>
      <h1>Rural &amp; Community Bank — Loan Offer Letter</h1>
      <p class="muted">Reference: <?= htmlspecialchars($loan['loan_reference']) ?> · Issued <?= date('j F Y') ?></p>
    </div>
  </div>

  <p>Dear <?= htmlspecialchars($loan['customer_name']) ?>,</p>
  <p>
    We are pleased to confirm that your loan application, reference
    <strong><?= htmlspecialchars($loan['loan_reference']) ?></strong>, has been approved
    on the terms set out below.
  </p>

  <table class="terms">
    <tr><td>Borrower</td><td style="text-align:left"><?= htmlspecialchars($loan['customer_name']) ?></td></tr>
    <tr><td>Ghana Card PIN</td><td style="text-align:left"><?= htmlspecialchars($loan['ghana_card_pin']) ?></td></tr>
    <tr><td>Principal Amount</td><td style="text-align:left">GHS <?= number_format((float) $loan['principal_amount'], 2) ?></td></tr>
    <tr><td>Annual Interest Rate</td><td style="text-align:left"><?= htmlspecialchars((string) $loan['interest_rate']) ?>%</td></tr>
    <tr><td>Duration</td><td style="text-align:left"><?= (int) $loan['duration_months'] ?> months</td></tr>
    <tr><td>Monthly Installment</td><td style="text-align:left">GHS <?= number_format($schedule['monthly_installment'], 2) ?></td></tr>
    <tr><td>Total Interest Payable</td><td style="text-align:left">GHS <?= number_format($schedule['total_interest'], 2) ?></td></tr>
    <tr><td>Total Repayment</td><td style="text-align:left">GHS <?= number_format($schedule['total_repayment'], 2) ?></td></tr>
    <tr><td>Purpose</td><td style="text-align:left"><?= htmlspecialchars($loan['loan_purpose']) ?></td></tr>
  </table>

  <h3 style="font-family: Arial, sans-serif; font-size: 14px;">Repayment Schedule</h3>
  <table>
    <thead>
      <tr>
        <th>#</th><th>Installment (GHS)</th><th>Principal (GHS)</th><th>Interest (GHS)</th><th>Balance (GHS)</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($schedule['rows'] as $row): ?>
      <tr>
        <td style="text-align:left"><?= $row['period'] ?></td>
        <td><?= number_format($row['installment'], 2) ?></td>
        <td><?= number_format($row['principal_portion'], 2) ?></td>
        <td><?= number_format($row['interest_portion'], 2) ?></td>
        <td><?= number_format($row['balance'], 2) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <p class="muted">
    This offer letter is generated from the bank's core loan tracking system and reflects
    the loan record as of <?= date('j F Y, g:i a') ?>. It does not replace the formal loan
    agreement, which must be signed by both parties prior to disbursement.
  </p>

  <div class="signature">
    <div>Authorized Signatory — Rural &amp; Community Bank</div>
    <div>Borrower Acknowledgement</div>
  </div>
</body>
</html>
