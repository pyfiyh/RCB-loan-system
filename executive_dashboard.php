<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/classes/RepaymentService.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}
if (!in_array($user['role'], ['CEO', 'BOARD_OF_DIRECTORS', 'SYSTEM_ADMIN'], true)) {
    header('Location: index.php');
    exit;
}

$repayments = new RepaymentService();
$kpis = $repayments->getPortfolioKpis();
$health = $repayments->getPortfolioHealthBuckets();
$trends = $repayments->getMonthlyTrends(6);
$branchDistribution = $repayments->getBranchDistribution();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Executive Dashboard — RCB Loan System</title>
<link rel="stylesheet" href="assets/css/app.css">
<style>
  .kpi-card { background:#fff; border:1px solid var(--slate-200); border-radius:14px; padding:20px; }
  .kpi-label { font-size:12px; color:var(--slate-500); margin:0 0 6px; }
  .kpi-value { font-size:24px; font-weight:700; margin:0; color:var(--slate-800); }
  .kpi-sub { font-size:11px; color:var(--slate-400); margin-top:4px; }
  .chart-card { background:#fff; border:1px solid var(--slate-200); border-radius:14px; padding:20px; }
  canvas { width:100%; height:260px; display:block; }
  @media print {
    .app-header, .no-print { display:none !important; }
    .chart-card, .kpi-card { break-inside: avoid; border:1px solid #ccc; }
    body { background:#fff; }
  }
</style>
</head>
<body>

  <header class="app-header no-print">
    <div class="container">
      <a href="index.php" class="brand-link">
        <div class="app-logo">RCB</div>
        <h1>Executive Dashboard</h1>
      </a>
      <div class="header-right">
        <button onclick="window.print()" class="btn-signout" style="border:none; cursor:pointer;">🖨 Print / Export Summary</button>
        <a href="index.php" class="btn-signout">← Dashboard</a>
      </div>
    </div>
  </header>

  <main class="container" style="padding-top:24px; padding-bottom:32px;">
    <div class="mb-3" style="display:none;" id="print-title">
      <h1 style="margin:0;">RCB — Executive Financial Summary</h1>
      <p class="text-muted text-sm">Generated <?= date('j F Y, g:i a') ?></p>
    </div>

    <!-- KPI cards -->
    <div class="grid grid-2 mb-4" style="grid-template-columns: repeat(4, 1fr); gap:16px;">
      <div class="kpi-card">
        <p class="kpi-label">Total Capital Disbursed</p>
        <p class="kpi-value">GHS <?= number_format($kpis['total_disbursed'], 2) ?></p>
        <p class="kpi-sub">Across all disbursed loans</p>
      </div>
      <div class="kpi-card">
        <p class="kpi-label">Expected Interest Revenue</p>
        <p class="kpi-value">GHS <?= number_format($kpis['total_expected_interest'], 2) ?></p>
        <p class="kpi-sub">Full-term interest on disbursed loans</p>
      </div>
      <div class="kpi-card">
        <p class="kpi-label">Repayments Collected</p>
        <p class="kpi-value">GHS <?= number_format($kpis['total_collected'], 2) ?></p>
        <p class="kpi-sub">Principal + interest received to date</p>
      </div>
      <div class="kpi-card">
        <p class="kpi-label">Overdue Balance</p>
        <p class="kpi-value" style="color:var(--red-700);">GHS <?= number_format($kpis['overdue_balance'], 2) ?></p>
        <p class="kpi-sub">Outstanding on overdue installments incl. penalties</p>
      </div>
    </div>

    <!-- Charts -->
    <div class="grid" style="grid-template-columns: 1fr 1fr; gap:16px;">
      <div class="chart-card">
        <h3 class="font-semibold mb-2" style="font-size:14px;">Loan Portfolio Health</h3>
        <canvas id="health-chart"></canvas>
        <div id="health-legend" class="mt-2"></div>
      </div>
      <div class="chart-card">
        <h3 class="font-semibold mb-2" style="font-size:14px;">Capital Disbursed by Branch</h3>
        <canvas id="branch-chart"></canvas>
        <div id="branch-legend" class="mt-2"></div>
      </div>
    </div>

    <div class="chart-card mt-3">
      <h3 class="font-semibold mb-1" style="font-size:14px;">Monthly Disbursement vs. Repayment Collection</h3>
      <div id="trend-legend" class="mb-2"></div>
      <canvas id="trend-chart" style="height:280px;"></canvas>
    </div>
  </main>

<script src="assets/js/charts.js"></script>
<script>
const HEALTH_DATA = [
  { label: 'Performing / Active', value: <?= (int) $health['performing_active'] ?>, color: '#059669' },
  { label: 'Overdue',             value: <?= (int) $health['overdue'] ?>,           color: '#dc2626' },
  { label: 'Fully Repaid',        value: <?= (int) $health['fully_repaid'] ?>,      color: '#0ea5e9' },
  { label: 'Pending Approval',    value: <?= (int) $health['pending_approval'] ?>,  color: '#f59e0b' },
];

const BRANCH_DATA = <?= json_encode(array_map(fn($b, $i) => [
    'label' => $b['branch_name'],
    'value' => (float) $b['total'],
    'color' => ['#065f46', '#059669', '#0ea5e9', '#f59e0b', '#7c3aed', '#dc2626'][$i % 6],
], $branchDistribution, array_keys($branchDistribution))) ?>;

const TREND_LABELS = <?= json_encode(array_column($trends, 'label')) ?>;
const TREND_DISBURSED = <?= json_encode(array_column($trends, 'disbursed')) ?>;
const TREND_COLLECTED = <?= json_encode(array_column($trends, 'collected')) ?>;

drawDonutChart(document.getElementById('health-chart'), HEALTH_DATA, { donut: true, legendEl: document.getElementById('health-legend') });
drawDonutChart(document.getElementById('branch-chart'), BRANCH_DATA, { donut: false, legendEl: document.getElementById('branch-legend') });
drawGroupedBarChart(
  document.getElementById('trend-chart'),
  TREND_LABELS,
  [
    { name: 'Disbursed', color: '#065f46', values: TREND_DISBURSED },
    { name: 'Collected', color: '#0ea5e9', values: TREND_COLLECTED },
  ],
  { legendEl: document.getElementById('trend-legend') }
);

window.addEventListener('beforeprint', () => { document.getElementById('print-title').style.display = 'block'; });
window.addEventListener('afterprint', () => { document.getElementById('print-title').style.display = 'none'; });
</script>
</body>
</html>
