<?php
declare(strict_types=1);
require_once __DIR__ . '/config/session.php';

$user = currentUser();
if (!$user) {
    header('Location: login.php');
    exit;
}

$roleLabels = [
    'BRANCH_CREDIT_OFFICER' => 'Branch Credit Officer',
    'BRANCH_MANAGER'        => 'Branch Manager',
    'HO_CREDIT_OFFICER'     => 'Head Office Credit Officer',
    'RISK_COMPLIANCE'       => 'Risk & Compliance',
    'CEO'                   => 'Chief Executive Officer',
    'BOARD_OF_DIRECTORS'    => 'Board of Directors',
    'SYSTEM_ADMIN'          => 'System Administrator',
];
$roleLabel = $roleLabels[$user['role']] ?? $user['role'];
$isOriginator = $user['role'] === 'BRANCH_CREDIT_OFFICER';
$isReviewer = in_array($user['role'], ['BRANCH_MANAGER', 'HO_CREDIT_OFFICER', 'RISK_COMPLIANCE', 'CEO', 'BOARD_OF_DIRECTORS'], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>RCB Loan Tracking &amp; Approval System</title>
<link rel="stylesheet" href="assets/css/app.css">
</head>
<body>

  <!-- ============================== HEADER ============================== -->
  <header class="app-header">
    <div class="container">
      <div class="brand-link">
        <div class="app-logo">RCB</div>
        <div>
          <h1>Loan Tracking &amp; Approval System</h1>
          <p class="subtitle">Rural &amp; Community Bank — Ghana</p>
        </div>
      </div>
      <nav class="header-nav">
        <a href="customers.php">Customers</a>
        <a href="reports.php">Reports</a>
        <a href="activity_log.php">Activity Log</a>
        <?php if (in_array($user['role'], ['CEO', 'BOARD_OF_DIRECTORS', 'SYSTEM_ADMIN'], true)): ?>
        <a href="executive_dashboard.php">Executive Dashboard</a>
        <?php endif; ?>
        <?php if ($user['role'] === 'SYSTEM_ADMIN'): ?>
        <a href="admin_users.php">Staff Accounts</a>
        <a href="settings.php">Settings</a>
        <?php endif; ?>
      </nav>
      <div class="header-right">
        <a href="notifications.php" class="bell" title="Notifications">
          🔔
          <span id="unread-badge" class="bell-badge hidden">0</span>
        </a>
        <div class="header-user">
          <p class="name"><?= htmlspecialchars($user['full_name']) ?></p>
          <p class="role"><?= htmlspecialchars($roleLabel) ?><?= $user['branch_name'] ? ' · ' . htmlspecialchars($user['branch_name']) : '' ?></p>
        </div>
        <a href="logout.php" class="btn-signout">Sign Out</a>
      </div>
    </div>
  </header>

  <!-- ============================== TABS ============================== -->
  <div class="container">
    <div class="tabs">
      <button class="tab active" data-tab="queue">
        My Review Queue <span class="tab-count" id="queue-count">0</span>
      </button>
      <?php if ($isOriginator): ?>
      <button class="tab" data-tab="new">New Loan Application</button>
      <?php endif; ?>
      <button class="tab" data-tab="calculator">Amortization Calculator</button>
    </div>
  </div>

  <main class="container" style="padding-top:24px; padding-bottom:24px;">

    <div id="toast" class="toast hidden"></div>

    <!-- ========================= QUEUE TAB ========================= -->
    <section id="tab-queue">
      <div class="flex-between mb-3">
        <h2 class="font-semibold" style="font-size:16px;">Loans Pending Your Action</h2>
        <button id="refresh-queue-btn" class="btn-ghost text-sm">⟳ Refresh</button>
      </div>

      <div id="queue-loading" class="empty-state">Loading queue…</div>
      <p id="queue-empty" class="empty-state bordered hidden">No loans are currently pending in your queue.</p>

      <div id="queue-table-wrap" class="card-flat table-wrap hidden">
        <table class="data-table">
          <thead>
            <tr>
              <th>Reference</th><th>Customer</th><th class="text-right">Principal (GHS)</th>
              <th>Branch</th><th>Submitted</th><th>Board Track</th><th></th>
            </tr>
          </thead>
          <tbody id="queue-rows"></tbody>
        </table>
        <div id="queue-pagination" class="pagination hidden">
          <button id="queue-prev-btn">← Previous</button>
          <span class="text-xs text-muted" id="queue-page-label"></span>
          <button id="queue-next-btn">Next →</button>
        </div>
      </div>
    </section>

    <?php if ($isOriginator): ?>
    <!-- ========================= NEW LOAN TAB ========================= -->
    <section id="tab-new" class="hidden" style="max-width:640px;">
      <h2 class="font-semibold mb-3" style="font-size:16px;">Originate New Loan Application</h2>
      <form id="new-loan-form" class="card">
        <div class="field" style="position:relative;">
          <label class="label">Customer</label>
          <div class="flex gap-2">
            <input type="text" id="customer-search" class="input" autocomplete="off"
                   placeholder="Type a name or Ghana Card / ID to search…">
            <button type="button" id="add-customer-btn" class="btn btn-primary btn-sm" style="white-space:nowrap;">+ Add New Customer</button>
          </div>
          <input type="hidden" name="customer_id" id="customer-select" required>
          <div id="customer-dropdown" class="card-flat hidden" style="position:absolute; z-index:20; width:100%; max-height:220px; overflow-y:auto; margin-top:4px;"></div>
          <div id="customer-info-box" class="detail-box mt-2 hidden"></div>
        </div>

        <div class="grid grid-2">
          <div class="field">
            <label class="label">Principal Amount (GHS)</label>
            <input type="number" step="0.01" min="1" name="principal_amount" id="principal-input" required class="input">
            <p class="text-xs mt-1" id="board-hint">Loans up to GHS 50,000 are finalized by the CEO.</p>
          </div>
          <div class="field">
            <label class="label">Annual Interest Rate (%)</label>
            <input type="number" step="0.01" min="0" name="interest_rate" required class="input">
          </div>
        </div>

        <div class="field">
          <label class="label">Duration (Months)</label>
          <input type="number" min="1" max="360" name="duration_months" required class="input">
        </div>

        <div class="field">
          <label class="label">Loan Purpose</label>
          <input type="text" name="loan_purpose" required maxlength="255" class="input">
        </div>

        <div class="field">
          <label class="label">Collateral Description</label>
          <textarea name="collateral_description" rows="2" class="input"></textarea>
        </div>

        <div class="field">
          <label class="label">Submission Notes (mandatory)</label>
          <textarea name="comments" required rows="2" placeholder="e.g. All KYC documents verified and attached." class="input"></textarea>
        </div>

        <button type="submit" id="submit-loan-btn" class="btn btn-primary btn-block">Submit to Branch Manager</button>
      </form>

      <div id="loan-doc-upload-box" class="card mt-3 hidden">
        <p class="text-sm font-medium mb-2">Attach a collateral valuation or supporting document for <span id="loan-doc-ref"></span> (optional)</p>
        <input type="file" id="loan-doc-input" accept=".jpg,.jpeg,.png,.pdf" class="text-sm">
        <p class="text-xs text-faint mt-1">JPG, PNG, or PDF, up to 5MB.</p>
      </div>
    </section>
    <?php endif; ?>

    <!-- ========================= CALCULATOR TAB ========================= -->
    <section id="tab-calculator" class="hidden">
      <h2 class="font-semibold mb-3" style="font-size:16px;">Reducing-Balance Amortization Calculator</h2>
      <div class="grid grid-lg-3">
        <div class="card" style="height:fit-content;">
          <div class="field">
            <label class="label">Principal (GHS)</label>
            <input type="number" min="1" step="0.01" id="calc-principal" value="15000" class="input">
          </div>
          <div class="field">
            <label class="label">Annual Interest Rate (%)</label>
            <input type="number" min="0" step="0.01" id="calc-rate" value="24" class="input">
          </div>
          <div class="field">
            <label class="label">Duration (Months)</label>
            <input type="number" min="1" max="360" id="calc-duration" value="12" class="input">
          </div>
          <div id="calc-summary" class="divider-top" style="display:none;">
            <div class="flex-between text-sm mb-1"><span class="text-muted">Monthly Installment</span><span class="font-semibold" id="calc-monthly"></span></div>
            <div class="flex-between text-sm mb-1"><span class="text-muted">Total Interest</span><span class="font-semibold" id="calc-interest"></span></div>
            <div class="flex-between text-sm"><span class="text-muted">Total Repayment</span><span class="font-semibold" id="calc-total"></span></div>
          </div>
        </div>

        <div class="card-flat" style="grid-column: span 2;">
          <div style="max-height:520px; overflow-y:auto;">
            <table class="data-table">
              <thead>
                <tr><th>#</th><th class="text-right">Installment</th><th class="text-right">Principal</th><th class="text-right">Interest</th><th class="text-right">Balance</th></tr>
              </thead>
              <tbody id="calc-rows"></tbody>
            </table>
            <p id="calc-empty" class="empty-state">Enter loan terms to generate a live schedule.</p>
          </div>
        </div>
      </div>
    </section>
  </main>

  <!-- ============================== REVIEW MODAL ============================== -->
  <div id="review-modal" class="modal-overlay hidden">
    <div class="modal-box">
      <div class="modal-header">
        <div>
          <h3 class="font-semibold" id="modal-loan-ref" style="margin:0;"></h3>
          <p class="text-xs text-faint" style="margin:2px 0 0;">Currently in: <span id="modal-loan-stage"></span> queue</p>
        </div>
        <button class="modal-close" id="modal-close-btn">&times;</button>
      </div>
      <div class="modal-body" id="modal-body"></div>
    </div>
  </div>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;
const USER_ROLE = <?= json_encode($user['role']) ?>;
const USER_IS_REVIEWER = <?= json_encode($isReviewer) ?>;
const COMMENT_CHIPS = [
  { emoji: '🟢', text: 'Documents verified & approved.' },
  { emoji: '🟡', text: 'Insufficient collateral — return for updates.' },
  { emoji: '🟡', text: 'Income statement or pay slip incomplete.' },
  { emoji: '🔴', text: 'High Debt-Service Ratio — loan rejected.' },
];
const ROLE_LABELS = {
  BRANCH_CREDIT_OFFICER: 'Branch Credit Officer', BRANCH_MANAGER: 'Branch Manager',
  HO_CREDIT_OFFICER: 'HO Credit Officer', RISK_COMPLIANCE: 'Risk & Compliance',
  CEO: 'CEO', BOARD_OF_DIRECTORS: 'Board of Directors',
};

let queuePage = 1;
let activeLoan = null;
let activeDocuments = [];
let activeRepayments = null;
let activeAuditTrail = [];
const DISBURSEMENT_ROLES = ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER', 'SYSTEM_ADMIN'];
const PAYMENT_RECORDING_ROLES = ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER', 'HO_CREDIT_OFFICER', 'SYSTEM_ADMIN'];

// ---------------------------------------------------------------- helpers
function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str ?? '';
  return div.innerHTML;
}
function generateIdempotencyKey() {
  // crypto.randomUUID() is native to every modern browser (no library,
  // no network) - fall back to a manual random string on anything old.
  if (window.crypto && typeof window.crypto.randomUUID === 'function') {
    return window.crypto.randomUUID();
  }
  return 'k-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
}
function formatMoney(v) {
  if (v === null || v === undefined || v === '') return '—';
  return Number(v).toLocaleString('en-GH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function formatDate(v) { return v ? new Date(v.replace(' ', 'T')).toLocaleDateString('en-GB') : ''; }
function formatDateTime(v) { return v ? new Date(v.replace(' ', 'T')).toLocaleString('en-GB') : ''; }
function prettyRole(role) { return ROLE_LABELS[role] || role; }

function showToast(ok, msg) {
  const toast = document.getElementById('toast');
  toast.textContent = msg;
  toast.className = 'toast ' + (ok ? 'toast-success' : 'toast-error');
  setTimeout(() => { toast.className = 'toast hidden'; }, 3500);
}

async function api(action, params = {}, method = 'GET') {
  let res;
  if (method === 'GET') {
    const qs = new URLSearchParams({ action, ...params }).toString();
    res = await fetch(`api/process_loan.php?${qs}`);
  } else {
    const body = new URLSearchParams({ action, csrf_token: CSRF_TOKEN, ...params });
    res = await fetch('api/process_loan.php', { method: 'POST', body });
  }
  return res.json();
}

// ---------------------------------------------------------------- tabs
document.querySelectorAll('.tab').forEach(btn => {
  btn.addEventListener('click', () => {
    document.querySelectorAll('.tab').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    ['queue', 'new', 'calculator'].forEach(name => {
      const section = document.getElementById('tab-' + name);
      if (section) section.classList.toggle('hidden', name !== btn.dataset.tab);
    });
  });
});

// ---------------------------------------------------------------- queue
async function loadQueue(page = 1) {
  document.getElementById('queue-loading').classList.remove('hidden');
  document.getElementById('queue-empty').classList.add('hidden');
  document.getElementById('queue-table-wrap').classList.add('hidden');

  const json = await api('get_queue', { page });
  document.getElementById('queue-loading').classList.add('hidden');

  if (!json.success) {
    showToast(false, json.message);
    return;
  }

  queuePage = json.data.page;
  document.getElementById('queue-count').textContent = json.data.total;

  if (json.data.rows.length === 0) {
    document.getElementById('queue-empty').classList.remove('hidden');
    return;
  }

  document.getElementById('queue-table-wrap').classList.remove('hidden');
  document.getElementById('queue-rows').innerHTML = json.data.rows.map(loan => `
    <tr>
      <td class="font-medium">${escapeHtml(loan.loan_reference)}</td>
      <td>${escapeHtml(loan.customer_name)}</td>
      <td class="text-right mono">${formatMoney(loan.principal_amount)}</td>
      <td class="text-muted">${escapeHtml(loan.branch_name)}</td>
      <td class="text-muted">${formatDate(loan.created_at)}</td>
      <td>${loan.requires_board_approval == 1
          ? '<span class="badge badge-amber">Board Required</span>'
          : '<span class="badge badge-slate">CEO Final</span>'}</td>
      <td class="text-right"><button class="btn btn-primary btn-sm review-btn" data-loan-id="${loan.id}">Review</button></td>
    </tr>
  `).join('');

  const pagination = document.getElementById('queue-pagination');
  if (json.data.total_pages > 1) {
    pagination.classList.remove('hidden');
    document.getElementById('queue-page-label').textContent = `Page ${json.data.page} of ${json.data.total_pages} (${json.data.total} total)`;
    document.getElementById('queue-prev-btn').disabled = json.data.page <= 1;
    document.getElementById('queue-next-btn').disabled = json.data.page >= json.data.total_pages;
  } else {
    pagination.classList.add('hidden');
  }

  document.querySelectorAll('.review-btn').forEach(btn => {
    btn.addEventListener('click', () => openReview(parseInt(btn.dataset.loanId, 10)));
  });
}

document.getElementById('refresh-queue-btn').addEventListener('click', () => loadQueue(queuePage));
document.getElementById('queue-prev-btn').addEventListener('click', () => loadQueue(queuePage - 1));
document.getElementById('queue-next-btn').addEventListener('click', () => loadQueue(queuePage + 1));

// ---------------------------------------------------------------- notifications bell
async function loadUnreadCount() {
  const json = await api('get_notifications');
  if (!json.success) return;
  const badge = document.getElementById('unread-badge');
  if (json.data.unread_count > 0) {
    badge.textContent = json.data.unread_count;
    badge.classList.remove('hidden');
  } else {
    badge.classList.add('hidden');
  }
}

// ---------------------------------------------------------------- review modal
async function openReview(loanId) {
  const json = await api('get_loan_detail', { loan_id: loanId });
  if (!json.success) { showToast(false, json.message); return; }

  activeLoan = json.data.loan;
  activeDocuments = json.data.documents;
  activeRepayments = json.data.repayments;
  activeAuditTrail = json.data.audit_trail;
  renderModal(activeAuditTrail);
  document.getElementById('review-modal').classList.remove('hidden');
}

function closeModal() {
  document.getElementById('review-modal').classList.add('hidden');
  activeLoan = null;
  activeDocuments = [];
  activeRepayments = null;
  activeAuditTrail = [];
}
document.getElementById('modal-close-btn').addEventListener('click', closeModal);
document.getElementById('review-modal').addEventListener('click', (e) => {
  if (e.target.id === 'review-modal') closeModal();
});
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') closeModal();
});

function renderDocuments() {
  if (activeDocuments.length === 0) return '<p class="text-faint text-xs">No documents attached.</p>';
  return '<ul style="list-style:none; padding:0; margin:0 0 8px;">' + activeDocuments.map(doc => `
    <li class="mb-1 text-sm">
      <a href="serve_document.php?id=${doc.id}" target="_blank">📎 ${escapeHtml(doc.doc_type)} — ${escapeHtml(doc.original_filename)}</a>
      <span class="text-xs text-faint">(${escapeHtml(doc.uploaded_by_name)}, ${formatDate(doc.uploaded_at)})</span>
    </li>
  `).join('') + '</ul>';
}

function renderTimeline(trail) {
  if (trail.length === 0) return '<p class="text-sm text-faint" style="margin-left:20px;">No audit history yet.</p>';
  return '<ol class="timeline">' + trail.map(entry => {
    const dotClass = entry.action_taken === 'RETURN' ? 'dot-amber' : (entry.action_taken === 'REJECT' ? 'dot-red' : 'dot-green');
    return `
      <li>
        <div class="timeline-dot ${dotClass}"></div>
        <p class="text-sm font-medium" style="margin:0;">
          ${escapeHtml(entry.actor_name)}
          <span class="text-faint" style="font-weight:400;">(${escapeHtml(prettyRole(entry.action_by_role))})</span>
          — ${escapeHtml(entry.action_taken)}
        </p>
        <p class="text-xs text-faint" style="margin:2px 0 0;">${formatDateTime(entry.action_timestamp)}</p>
        <p class="timeline-comment">${escapeHtml(entry.comments)}</p>
      </li>
    `;
  }).join('') + '</ol>';
}

function renderActionPanel() {
  const loan = activeLoan;

  if (loan.status === 'PENDING' && loan.current_stage_role === USER_ROLE && USER_IS_REVIEWER) {
    return `
      <div class="divider-top">
        <label class="label">Auditor Comments / Justification <span class="required">*</span></label>
        <div class="flex flex-wrap gap-1 mb-2">
          ${COMMENT_CHIPS.map((c, i) => `<button type="button" class="chip" data-chip-index="${i}">${c.emoji} ${escapeHtml(c.text)}</button>`).join('')}
        </div>
        <textarea id="action-comments" rows="3" class="input" placeholder="Required before any decision can be recorded…"></textarea>
        <div class="flex flex-wrap gap-2 mt-3">
          <button class="btn btn-primary btn-flex" id="approve-btn" disabled>✓ Approve</button>
          <button class="btn btn-warning btn-flex" id="return-btn" disabled>↩ Return</button>
          <button class="btn btn-danger btn-flex" id="reject-btn" disabled>✕ Reject</button>
        </div>
      </div>
    `;
  }

  if (loan.status === 'PENDING' && loan.current_stage_role === 'BRANCH_CREDIT_OFFICER' && USER_ROLE === 'BRANCH_CREDIT_OFFICER') {
    return `
      <div class="divider-top">
        <label class="label">Resubmission Notes <span class="required">*</span></label>
        <textarea id="action-comments" rows="3" class="input" placeholder="Explain what was corrected before resubmitting…"></textarea>
        <button class="btn btn-primary btn-block mt-3" id="resubmit-btn" disabled>↻ Resubmit to Branch Manager</button>
      </div>
    `;
  }

  if (loan.status === 'APPROVED' && !loan.disbursed_at) {
    const letterLink = `<a href="offer_letter.php?loan_id=${loan.id}" target="_blank" class="text-xs font-medium">View Offer Letter →</a>`;
    if (DISBURSEMENT_ROLES.includes(USER_ROLE)) {
      return `
        <div class="divider-top">
          <div class="flex-between mb-2">
            <span class="badge badge-green" style="padding:6px 12px;">Approved — awaiting disbursement</span>
            ${letterLink}
          </div>
          <label class="label">Disbursement Notes <span class="required">*</span></label>
          <textarea id="action-comments" rows="2" class="input" placeholder="e.g. Funds transferred to customer's mobile money wallet."></textarea>
          <button class="btn btn-primary btn-block mt-3" id="disburse-btn" disabled>💵 Mark as Disbursed</button>
        </div>
      `;
    }
    return `<div class="divider-top flex-between"><span class="badge badge-green" style="padding:6px 12px;">Approved — awaiting disbursement</span>${letterLink}</div>`;
  }

  if (loan.status === 'APPROVED' && loan.disbursed_at) {
    return `
      <div class="divider-top">
        <div class="flex-between mb-3">
          <span class="badge badge-green" style="padding:6px 12px;">Disbursed ${formatDate(loan.disbursed_at)}</span>
          <a href="offer_letter.php?loan_id=${loan.id}" target="_blank" class="text-xs font-medium">View Offer Letter →</a>
        </div>
        ${renderRepaymentSchedule()}
      </div>
    `;
  }

  if (loan.status !== 'PENDING') {
    const badgeClass = loan.status === 'APPROVED' ? 'badge-green' : 'badge-red';
    const letterLink = loan.status === 'APPROVED'
      ? `<a href="offer_letter.php?loan_id=${loan.id}" target="_blank" class="text-xs font-medium">View Offer Letter →</a>` : '';
    return `<div class="divider-top flex-between"><span class="badge ${badgeClass}" style="padding:6px 12px;">Final status: ${loan.status}</span>${letterLink}</div>`;
  }

  return '';
}

function renderRepaymentSchedule() {
  if (!activeRepayments) return '';
  const { rows, summary } = activeRepayments;
  const canRecord = PAYMENT_RECORDING_ROLES.includes(USER_ROLE);

  const summaryHtml = `
    <div class="grid grid-2 mb-3" style="font-size:13px;">
      <div>Total Due: <strong>${formatMoney(summary.total_due)}</strong> GHS</div>
      <div>Total Paid: <strong style="color:var(--emerald-700);">${formatMoney(summary.total_paid)}</strong> GHS</div>
      <div>Outstanding: <strong>${formatMoney(summary.outstanding)}</strong> GHS</div>
      <div>Overdue: <strong style="color:${summary.overdue_count > 0 ? 'var(--red-700)' : 'inherit'};">${summary.overdue_count} installment(s), ${formatMoney(summary.overdue_balance)} GHS</strong></div>
    </div>
  `;

  const rowsHtml = rows.map(r => {
    const statusBadge = {
      PENDING: '<span class="badge badge-slate">Pending</span>',
      PARTIAL: '<span class="badge badge-amber">Partial</span>',
      PAID: '<span class="badge badge-green">Paid</span>',
      OVERDUE: '<span class="badge badge-red">Overdue</span>',
    }[r.status] || r.status;

    const owed = (parseFloat(r.amount_due) + parseFloat(r.penalty_amount) - parseFloat(r.amount_paid)).toFixed(2);
    // One idempotency key per rendered form - stable until the schedule is
    // re-rendered (e.g. after a successful payment), so a double-click on
    // the same button always sends the same key and gets deduped server-side.
    const idempotencyKey = generateIdempotencyKey();
    const recordForm = canRecord && r.status !== 'PAID' ? `
      <div class="flex gap-1 mt-1">
        <input type="number" step="0.01" min="0.01" max="${owed}" placeholder="Amount" class="input" style="padding:4px 8px; font-size:12px; width:90px;" id="pay-amount-${r.id}">
        <button class="btn btn-primary btn-sm record-payment-btn" data-repayment-id="${r.id}" data-idempotency-key="${idempotencyKey}" style="padding:4px 10px;">Record</button>
      </div>
    ` : '';

    return `
      <tr>
        <td>#${r.installment_number}</td>
        <td class="text-muted text-xs">${formatDate(r.due_date)}</td>
        <td class="text-right mono">${formatMoney(r.amount_due)}</td>
        <td class="text-right mono" style="color:var(--red-700);">${parseFloat(r.penalty_amount) > 0 ? formatMoney(r.penalty_amount) : '—'}</td>
        <td class="text-right mono">${formatMoney(r.amount_paid)}</td>
        <td>${statusBadge}${recordForm}</td>
      </tr>
    `;
  }).join('');

  return `
    <p class="section-label">Repayment Schedule</p>
    ${summaryHtml}
    <div class="table-wrap" style="max-height:280px; overflow-y:auto; border:1px solid var(--slate-200); border-radius:10px;">
      <table class="data-table">
        <thead><tr><th>#</th><th>Due</th><th class="text-right">Due (GHS)</th><th class="text-right">Penalty</th><th class="text-right">Paid</th><th>Status</th></tr></thead>
        <tbody>${rowsHtml}</tbody>
      </table>
    </div>
  `;
}

function renderModal(trail) {
  const loan = activeLoan;
  document.getElementById('modal-loan-ref').textContent = loan.loan_reference;
  document.getElementById('modal-loan-stage').textContent = prettyRole(loan.current_stage_role);

  const boardWarning = loan.requires_board_approval == 1
    ? '<p class="text-xs mt-1" style="color:#d97706; font-weight:500;">⚠ Exceeds GHS 50,000 — routes through the Board</p>' : '';
  const collateral = loan.collateral_description
    ? `<div class="mt-2"><p class="section-label">Collateral</p><p>${escapeHtml(loan.collateral_description)}</p></div>` : '';

  document.getElementById('modal-body').innerHTML = `
    <div class="grid grid-2">
      <div class="detail-box">
        <p class="section-label">Customer</p>
        <p class="font-medium" style="margin:0;">${escapeHtml(loan.customer_name)}</p>
        <p class="text-muted" style="margin:2px 0 0;">Ghana Card: ${escapeHtml(loan.ghana_card_pin)}</p>
        <p class="text-muted" style="margin:2px 0 0;">Phone: ${escapeHtml(loan.phone_number)}</p>
      </div>
      <div class="detail-box">
        <p class="section-label">Financials</p>
        <p style="margin:0;">Principal: <strong>${formatMoney(loan.principal_amount)}</strong> GHS</p>
        <p style="margin:2px 0 0;">Rate: ${escapeHtml(String(loan.interest_rate))}% p.a.</p>
        <p style="margin:2px 0 0;">Duration: ${loan.duration_months} months</p>
        ${boardWarning}
      </div>
    </div>

    <div>
      <p class="section-label">Purpose</p>
      <p>${escapeHtml(loan.loan_purpose)}</p>
      ${collateral}
    </div>

    <div>
      <p class="section-label">Documents</p>
      ${renderDocuments()}
      <input type="file" id="modal-doc-input" accept=".jpg,.jpeg,.png,.pdf" class="text-xs">
    </div>

    <div>
      <p class="section-label">Audit Trail</p>
      ${renderTimeline(trail)}
    </div>

    ${renderActionPanel()}
  `;

  const commentsBox = document.getElementById('action-comments');
  if (commentsBox) {
    const toggleButtons = () => {
      const enabled = commentsBox.value.trim().length > 0;
      ['approve-btn', 'return-btn', 'reject-btn', 'resubmit-btn'].forEach(id => {
        const btn = document.getElementById(id);
        if (btn) btn.disabled = !enabled;
      });
    };
    commentsBox.addEventListener('input', toggleButtons);

    document.querySelectorAll('.chip').forEach(chip => {
      chip.addEventListener('click', () => {
        commentsBox.value = COMMENT_CHIPS[parseInt(chip.dataset.chipIndex, 10)].text;
        commentsBox.dispatchEvent(new Event('input'));
        commentsBox.focus();
      });
    });

    const wire = (id, action) => {
      const btn = document.getElementById(id);
      if (!btn) return;
      btn.addEventListener('click', async () => {
        const comments = commentsBox.value.trim();
        if (!comments) return;
        btn.disabled = true;
        const json = await api(action, { loan_id: loan.id, comments }, 'POST');
        showToast(json.success, json.message);
        if (json.success) {
          closeModal();
          loadQueue(queuePage);
          loadUnreadCount();
        } else {
          btn.disabled = false;
        }
      });
    };
    wire('approve-btn', 'approve_loan');
    wire('return-btn', 'return_loan');
    wire('reject-btn', 'reject_loan');
    wire('resubmit-btn', 'resubmit_loan');

    const disburseBtn = document.getElementById('disburse-btn');
    if (disburseBtn) {
      disburseBtn.addEventListener('click', async () => {
        const comments = commentsBox.value.trim();
        if (!comments) return;
        disburseBtn.disabled = true;
        const json = await api('disburse_loan', { loan_id: loan.id, comments }, 'POST');
        showToast(json.success, json.message);
        if (json.success) {
          closeModal();
          loadQueue(queuePage);
          loadUnreadCount();
        } else {
          disburseBtn.disabled = false;
        }
      });
    }
  }

  document.querySelectorAll('.record-payment-btn').forEach(btn => {
    btn.addEventListener('click', async () => {
      const repaymentId = btn.dataset.repaymentId;
      const idempotencyKey = btn.dataset.idempotencyKey;
      const amountInput = document.getElementById('pay-amount-' + repaymentId);
      const amount = parseFloat(amountInput.value);
      if (!amount || amount <= 0) {
        showToast(false, 'Enter a valid payment amount first.');
        return;
      }
      btn.disabled = true;
      const json = await api('record_payment', {
        repayment_id: repaymentId,
        amount_paid: amount,
        idempotency_key: idempotencyKey,
      }, 'POST');
      showToast(json.success, json.message);
      if (json.success) {
        activeRepayments = json.data.repayments;
        renderModal(activeAuditTrail); // full re-render: refreshes schedule (and idempotency keys) cleanly
        loadUnreadCount();
      } else {
        btn.disabled = false;
      }
    });
  });

  const modalDocInput = document.getElementById('modal-doc-input');
  if (modalDocInput) {
    modalDocInput.addEventListener('change', (e) => uploadLoanDoc(e, loan.id, true));
  }
}

// ---------------------------------------------------------------- document upload
async function uploadLoanDoc(event, loanId, isModal) {
  const file = event.target.files[0];
  if (!file) return;
  const body = new FormData();
  body.append('action', 'upload_document');
  body.append('csrf_token', CSRF_TOKEN);
  body.append('owner_type', 'LOAN');
  body.append('owner_id', loanId);
  body.append('doc_type', 'SUPPORTING_DOCUMENT');
  body.append('file', file);
  const res = await fetch('api/process_loan.php', { method: 'POST', body });
  const json = await res.json();
  showToast(json.success, json.success ? 'Document attached.' : json.message);
  if (json.success && isModal && activeLoan && activeLoan.id === loanId) {
    activeDocuments.unshift(json.data.document);
    document.querySelector('#modal-body > div:nth-child(3)').outerHTML = `
      <div><p class="section-label">Documents</p>${renderDocuments()}<input type="file" id="modal-doc-input" accept=".jpg,.jpeg,.png,.pdf" class="text-xs"></div>
    `;
    document.getElementById('modal-doc-input').addEventListener('change', (e) => uploadLoanDoc(e, loanId, true));
  }
}

<?php if ($isOriginator): ?>
// ---------------------------------------------------------------- new loan tab: customer autocomplete
let customersCache = [];

async function loadCustomers() {
  const json = await api('get_customers');
  if (!json.success) return;
  customersCache = json.data.customers;

  // Quick-onboard return flow: index.php?tab=new&customer_id=123
  const params = new URLSearchParams(window.location.search);
  const returnedCustomerId = params.get('customer_id');
  if (params.get('tab') === 'new' && returnedCustomerId) {
    document.querySelector('.tab[data-tab="new"]')?.click();
    const match = customersCache.find(c => String(c.id) === String(returnedCustomerId));
    if (match) selectCustomer(match);
  }
}

function renderCustomerDropdown(matches) {
  const box = document.getElementById('customer-dropdown');
  if (matches.length === 0) {
    box.innerHTML = '<div class="text-xs text-faint" style="padding:10px 12px;">No matching customers. Try "+ Add New Customer".</div>';
  } else {
    box.innerHTML = matches.slice(0, 8).map(c => `
      <div class="customer-option" data-id="${c.id}" style="padding:8px 12px; cursor:pointer; border-bottom:1px solid var(--slate-100);">
        <div class="font-medium text-sm">${escapeHtml(c.full_name)}</div>
        <div class="text-xs text-faint">${escapeHtml(c.ghana_card_pin)} · ${escapeHtml(c.phone_number || '—')}</div>
      </div>
    `).join('');
    box.querySelectorAll('.customer-option').forEach(el => {
      el.addEventListener('mouseenter', () => { el.style.background = 'var(--slate-50)'; });
      el.addEventListener('mouseleave', () => { el.style.background = ''; });
      el.addEventListener('click', () => {
        const match = customersCache.find(c => String(c.id) === el.dataset.id);
        if (match) selectCustomer(match);
      });
    });
  }
  box.classList.remove('hidden');
}

function selectCustomer(c) {
  document.getElementById('customer-select').value = c.id;
  document.getElementById('customer-search').value = `${c.full_name} — ${c.ghana_card_pin}`;
  document.getElementById('customer-dropdown').classList.add('hidden');

  const infoBox = document.getElementById('customer-info-box');
  infoBox.classList.remove('hidden');
  infoBox.innerHTML = `
    <p class="section-label">Customer on File</p>
    <p style="margin:0;">Phone: <strong>${escapeHtml(c.phone_number || '—')}</strong></p>
    <p style="margin:2px 0 0;">Ghana Card / ID: <strong>${escapeHtml(c.ghana_card_pin)}</strong></p>
    <p style="margin:2px 0 0;">Monthly Income: <strong>${c.monthly_income ? formatMoney(c.monthly_income) + ' GHS' : 'Not on file'}</strong></p>
    ${c.employment_status ? `<p style="margin:2px 0 0;">Employment: <strong>${escapeHtml(c.employment_status)}</strong></p>` : ''}
  `;
}

function clearCustomerSelection() {
  document.getElementById('customer-select').value = '';
  document.getElementById('customer-info-box').classList.add('hidden');
}

const customerSearchInput = document.getElementById('customer-search');
customerSearchInput.addEventListener('input', () => {
  clearCustomerSelection();
  const q = customerSearchInput.value.trim().toLowerCase();
  if (q.length === 0) {
    document.getElementById('customer-dropdown').classList.add('hidden');
    return;
  }
  const matches = customersCache.filter(c =>
    c.full_name.toLowerCase().includes(q) || c.ghana_card_pin.toLowerCase().includes(q)
  );
  renderCustomerDropdown(matches);
});
customerSearchInput.addEventListener('focus', () => {
  if (customerSearchInput.value.trim().length > 0) customerSearchInput.dispatchEvent(new Event('input'));
});
document.addEventListener('click', (e) => {
  if (!e.target.closest('#customer-search') && !e.target.closest('#customer-dropdown')) {
    document.getElementById('customer-dropdown').classList.add('hidden');
  }
});

document.getElementById('add-customer-btn').addEventListener('click', () => {
  window.location.href = 'add_customer.php?return_to=loan_form';
});

document.getElementById('principal-input').addEventListener('input', (e) => {
  const hint = document.getElementById('board-hint');
  if (parseFloat(e.target.value) > 50000) {
    hint.textContent = 'This amount will require Board of Directors approval after the CEO.';
    hint.style.color = '#d97706';
  } else {
    hint.textContent = 'Loans up to GHS 50,000 are finalized by the CEO.';
    hint.style.color = '';
  }
});

const newLoanForm = document.getElementById('new-loan-form');
newLoanForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  if (!document.getElementById('customer-select').value) {
    showToast(false, 'Please search and select a customer first.');
    return;
  }
  const btn = document.getElementById('submit-loan-btn');
  btn.disabled = true;
  btn.textContent = 'Submitting…';

  const body = new URLSearchParams(new FormData(newLoanForm));
  body.append('action', 'submit_loan');
  body.append('csrf_token', CSRF_TOKEN);

  const res = await fetch('api/process_loan.php', { method: 'POST', body });
  const json = await res.json();
  btn.disabled = false;
  btn.textContent = 'Submit to Branch Manager';
  showToast(json.success, json.message);

  if (json.success) {
    newLoanForm.reset();
    customerSearchInput.value = '';
    clearCustomerSelection();
    loadQueue();
    const box = document.getElementById('loan-doc-upload-box');
    box.classList.remove('hidden');
    document.getElementById('loan-doc-ref').textContent = json.data.loan.loan_reference;
    document.getElementById('loan-doc-input').onchange = (e) => uploadLoanDoc(e, json.data.loan.id, false);
  }
});

loadCustomers();
<?php endif; ?>


// ---------------------------------------------------------------- calculator
let calcDebounce = null;
function scheduleCalc() {
  clearTimeout(calcDebounce);
  calcDebounce = setTimeout(runCalculator, 400);
}
['calc-principal', 'calc-rate', 'calc-duration'].forEach(id => {
  document.getElementById(id).addEventListener('input', scheduleCalc);
});

async function runCalculator() {
  const principal = parseFloat(document.getElementById('calc-principal').value) || 0;
  const rate = parseFloat(document.getElementById('calc-rate').value) || 0;
  const duration = parseInt(document.getElementById('calc-duration').value, 10) || 0;

  if (principal <= 0 || duration <= 0) {
    document.getElementById('calc-summary').style.display = 'none';
    document.getElementById('calc-empty').classList.remove('hidden');
    document.getElementById('calc-rows').innerHTML = '';
    return;
  }

  const json = await api('calculate_amortization', { principal, annual_rate: rate, duration_months: duration }, 'POST');
  if (!json.success) return;

  const schedule = json.data.schedule;
  document.getElementById('calc-summary').style.display = 'block';
  document.getElementById('calc-monthly').textContent = formatMoney(schedule.monthly_installment);
  document.getElementById('calc-interest').textContent = formatMoney(schedule.total_interest);
  document.getElementById('calc-total').textContent = formatMoney(schedule.total_repayment);

  document.getElementById('calc-empty').classList.add('hidden');
  document.getElementById('calc-rows').innerHTML = schedule.rows.map(row => `
    <tr>
      <td class="text-muted">${row.period}</td>
      <td class="text-right mono">${formatMoney(row.installment)}</td>
      <td class="text-right mono" style="color:var(--emerald-700);">${formatMoney(row.principal_portion)}</td>
      <td class="text-right mono" style="color:var(--amber-600);">${formatMoney(row.interest_portion)}</td>
      <td class="text-right mono">${formatMoney(row.balance)}</td>
    </tr>
  `).join('');
}

// ---------------------------------------------------------------- init
loadQueue();
loadUnreadCount();
runCalculator();

// Deep-link support: index.php?loan_id=123 opens that loan's review modal
// directly, since approved/disbursed loans no longer appear in anyone's
// queue once actioned. Used by the "Manage" link on reports.php.
(function () {
  const params = new URLSearchParams(window.location.search);
  const targetLoanId = params.get('loan_id');
  if (targetLoanId) {
    openReview(parseInt(targetLoanId, 10));
  }
})();
</script>
</body>
</html>
