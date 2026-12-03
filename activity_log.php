<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/db.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}

$db = Database::getConnection();
$stmt = $db->query(
    "SELECT 'AUDIT' AS source, al.action_timestamp AS ts, al.action_taken AS action,
            al.comments AS detail, u.full_name AS actor, l.loan_reference AS loan_ref, l.id AS loan_id
     FROM loan_audit_logs al
     JOIN users u ON u.id = al.action_by_user_id
     JOIN loans l ON l.id = al.loan_id

     UNION ALL

     SELECT 'PAYMENT' AS source, r.updated_at AS ts, 'PAYMENT' AS action,
            CONCAT('Installment #', r.installment_number, ': GHS ', FORMAT(r.amount_paid, 2), ' recorded (status: ', r.status, ')') AS detail,
            COALESCE(u.full_name, 'System') AS actor, l.loan_reference AS loan_ref, l.id AS loan_id
     FROM loan_repayments r
     JOIN loans l ON l.id = r.loan_id
     LEFT JOIN users u ON u.id = r.recorded_by
     WHERE r.paid_date IS NOT NULL

     ORDER BY ts DESC
     LIMIT 150"
);
$entries = $stmt->fetchAll();

$actionMeta = [
    'SUBMIT'   => ['label' => 'Submitted',   'class' => 'badge-slate'],
    'APPROVE'  => ['label' => 'Approved',    'class' => 'badge-green'],
    'RETURN'   => ['label' => 'Returned',    'class' => 'badge-amber'],
    'REJECT'   => ['label' => 'Rejected',    'class' => 'badge-red'],
    'DISBURSE' => ['label' => 'Disbursed',   'class' => 'badge-green'],
    'PAYMENT'  => ['label' => 'Payment',     'class' => 'badge-slate'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Activity Log — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>

  <header class="app-header">
    <div class="container">
      <a href="index.php" class="brand-link">
        <div class="app-logo">RCB</div>
        <h1>Activity Log</h1>
      </a>
      <a href="index.php" class="btn-signout">← Dashboard</a>
    </div>
  </header>

  <main class="container-sm" style="padding-top:24px; padding-bottom:24px;">
    <p class="text-sm text-muted mb-3">
      The most recent 150 loan status transitions and recorded repayments across the bank, newest first.
    </p>

    <div class="card-flat table-wrap">
      <table class="data-table">
        <thead>
          <tr><th>When</th><th>Loan</th><th>Action</th><th>By</th><th>Detail</th></tr>
        </thead>
        <tbody>
          <?php foreach ($entries as $e): ?>
          <?php $meta = $actionMeta[$e['action']] ?? ['label' => $e['action'], 'class' => 'badge-slate']; ?>
          <tr>
            <td class="text-muted text-xs" style="white-space:nowrap;"><?= htmlspecialchars(date('j M Y, g:i a', strtotime($e['ts']))) ?></td>
            <td class="font-medium"><?= htmlspecialchars($e['loan_ref']) ?></td>
            <td><span class="badge <?= $meta['class'] ?>"><?= htmlspecialchars($meta['label']) ?></span></td>
            <td class="text-muted"><?= htmlspecialchars($e['actor']) ?></td>
            <td class="text-sm"><?= htmlspecialchars($e['detail']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php if (empty($entries)): ?>
        <p class="empty-state">No activity recorded yet.</p>
      <?php endif; ?>
    </div>
  </main>
</body>
</html>
