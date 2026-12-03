# RCB Loan Tracking & Approval System — v3.1

A production-oriented Ghanaian Rural/Community Bank loan approval workflow,
built for local XAMPP development. v3 extended the approval pipeline with
what happens *after* approval — disbursement, a real repayment schedule,
overdue/penalty tracking with admin-configurable settings — plus bulk
customer onboarding, an activity feed, and an executive analytics dashboard.
**v3.1 is a hardening pass**: duplicate-payment protection, a set of
automated financial tests, closed audit-coverage and transaction-safety
gaps found during verification. No new business features — see §8.

**Fully offline-safe.** No CDN, no external API calls anywhere in the app —
styling is a local stylesheet, interactivity is hand-written JavaScript,
and even the executive dashboard's charts are drawn on plain `<canvas>`
rather than pulled from a charting library's CDN. See §5.

## 1. Setup (XAMPP)

**Fresh install:**
1. Copy this folder to `C:\xampp\htdocs\bank_loan_system\`.
2. Start **Apache** and **MySQL** in the XAMPP control panel.
3. In `http://localhost/phpmyadmin`, run `schema.sql` (Import, or paste
   into the SQL tab). This creates `rcb_loan_db`, seeds 7 staff accounts,
   2 customers, 2 sample loans, and the default `grace_period_days` (7) /
   `overdue_penalty_rate_percent` (2.00) settings.
4. If MySQL root has a password, set it in `config/db.php` (`DB_PASS`).
5. Visit `http://localhost/bank_loan_system/login.php`.

**Upgrading an existing install:** run whichever migration matches what
you're on, in order — each only adds what's new and never touches
existing rows:
- v1 → v2: `migration_v1_to_v2.sql`
- v2 → v3: `migration_v2_to_v3.sql`
- v3 → v3.1: `migration_v3_to_v3.1.sql`

**Demo accounts** (password: `Password@123`):

| Username | Role |
|---|---|
| `ama.owusu` | Branch Credit Officer — originates loans, disburses, records payments |
| `kojo.mensah` | Branch Manager — reviews loans, disburses, records payments |
| `efua.asante` | HO Credit Officer — reviews loans, records payments |
| `yaw.boateng` | Risk & Compliance — reviews loans |
| `abena.darko` | CEO — final approval ≤ GHS 50,000; executive dashboard |
| `kwame.addo` | Board of Directors — final approval > GHS 50,000; executive dashboard |
| `admin` | System Admin — staff accounts, settings, executive dashboard; no approval rights |

Sign-in is a single step (password only) — two-factor is present in the
schema (`login_otps`, `verify_otp.php`) but disabled in `login.php` at
your request.

**Automated tests:** `php tests/run_all_tests.php` — see `tests/README.md`.

## 2. What's new in v3

| Area | What was added |
|---|---|
| **Disbursement & repayment tracking** | New `loan_repayments` table + `classes/RepaymentService.php`. Once a loan is `APPROVED`, an authorized user (Branch Credit Officer, Branch Manager, or Admin) can mark it **Disbursed** from the review modal — this snapshots the amortization schedule into one row per installment and starts the repayment clock. Payments are then recorded per installment (partial payments accumulate; an installment moves PENDING → PARTIAL → PAID as they come in). |
| **Configurable overdue penalty** | `system_settings` table + `settings.php` (SYSTEM_ADMIN only). Two knobs — grace period (days) and overdue penalty rate (%) — drive the overdue logic everywhere via `SettingsService`. Change them without touching code; `RepaymentService::refreshOverdueStatuses()` re-evaluates every unpaid installment lazily whenever repayment data is read, applying the penalty once per installment the first time it crosses the grace period. |
| **Quick-select comment chips** | The approve/return/reject panel in the review modal now shows four clickable chips (🟢 documents verified, 🟡 insufficient collateral, 🟡 incomplete income docs, 🔴 high DSR) above the comments box — clicking one fills the textarea, which stays fully editable. |
| **Bulk customer CSV import** | `import_customers.php` + `sample_customers_template.csv`. Upload a CSV (Full Name, Phone, Ghana Card / ID, Address, Employment Status, Net Monthly Income) and get an imported/skipped summary with a reason per skipped row (duplicate ID, missing required field). Because bulk-imported legacy customers won't have full KYC on day one, `customers.date_of_birth` / `gender` / `ghana_post_address` are nullable as of v3 and the strict Ghana Card format `CHECK` constraint was dropped at the DB level (still enforced in the app for the manual intake form). |
| **Smart customer search + quick onboarding** | The New Loan form's customer field is now type-to-filter instead of a long `<select>`, and selecting a match shows their phone/ID/income inline. A "+ Add New Customer" button opens `add_customer.php` (a shorter, essentials-only form) and returns you straight to the loan form with that customer pre-selected. |
| **In-app Activity Log** | `activity_log.php` — a single chronological feed merging every loan-workflow transition (`loan_audit_logs`) with every recorded repayment, newest first, viewable by any signed-in staff member. |
| **Executive Dashboard** | `executive_dashboard.php`, restricted to `CEO` / `BOARD_OF_DIRECTORS` / `SYSTEM_ADMIN`. Four KPI cards (capital disbursed, expected interest, repayments collected, overdue balance) plus a portfolio-health donut, a per-branch distribution chart, and a 6-month disbursement-vs-collection bar chart — with a Print / Export button. See §5 for why the charts aren't Chart.js. |

## 3. Workflow logic (`LoanWorkflow.php`, unchanged since v1)

```
BRANCH_CREDIT_OFFICER --submit--> BRANCH_MANAGER --> HO_CREDIT_OFFICER
   --> RISK_COMPLIANCE --> CEO
        |-- principal <= 50,000 GHS --> APPROVED / REJECTED (terminal)
        |-- principal >  50,000 GHS --> BOARD_OF_DIRECTORS --> APPROVED / REJECTED

APPROVED --disburse--> DISBURSED (repayment schedule generated, see §2)
```

- **Approve** advances exactly one stage (CEO conditional gate above).
- **Return** moves exactly one stage backward; returning to the Branch
  Credit Officer notifies that specific originator, who uses the distinct
  **Resubmit** action to push it forward again.
- **Reject** is terminal from any stage. **Disbursement** is one-way and
  only possible once, from `APPROVED`.
- Every transition (including disbursement) runs inside a
  `SELECT ... FOR UPDATE` transaction with an audit row written atomically.
- Server-side role/queue matching enforces segregation of duties on every
  write, not just in the UI.

## 4. Repayment data model — one thing worth knowing

Each `loan_repayments` row is **one installment**, mutated as payments
come in (`amount_paid` accumulates on the same row) rather than an
append-only ledger of individual payment transactions. That's enough to
drive the overdue logic and every KPI in this build, but if your bank
needs a full transaction-level payment history later (e.g. "show me
every individual payment event on installment #4, not just the running
total"), that's a real schema change — a `payment_transactions` table
keyed to `loan_repayments`, with `RepaymentService::recordPayment()`
inserting there instead of updating in place.

## 5. Going live: what to actually swap in

- **Real email/SMS**: `classes/NotificationService.php` has a single
  `send()` method with a `TODO` block for PHPMailer / a Ghanaian SMS
  gateway (Hubtel, mNotify).
- **Real PDF generation**: `offer_letter.php` renders print-optimized
  HTML (Print → Save as PDF) rather than a server-generated binary,
  since this environment has no package-manager access to install a PDF
  library. Swap in TCPDF or mPDF if you need true server-side PDFs.
- **Charts**: `executive_dashboard.php` draws its donut/bar charts with
  hand-written `<canvas>` code (`assets/js/charts.js`) instead of
  Chart.js, because Chart.js only ships as an npm package or a CDN
  script — and this system deliberately has zero CDN dependencies (see
  §1 of the v2 changelog: Tailwind/Alpine.js from a CDN silently failed
  on an offline/LAN-only branch machine). If you later have reliable
  internet or can vendor `chart.js` locally under `assets/js/`, swap the
  two `drawXChart()` calls for Chart.js equivalents — the KPI/PHP data
  layer underneath doesn't change.
- **DEV_MODE_SHOW_NOTIFICATIONS**: flip off in `NotificationService`
  once real email/SMS is wired up.

## 6. Security notes

- PDO with `ATTR_EMULATE_PREPARES = false` everywhere; no string-built SQL.
- `password_hash()`/`password_verify()` bcrypt auth; reset tokens are
  hashed the same way, never stored or logged in plaintext.
- CSRF tokens on every state-changing request, including the new
  disbursement/payment/settings/import actions.
- `.htaccess` (`Require all denied`) on `config/` and `classes/`; uploads
  stored outside any web-executable/listable path.
- Uploaded files (including CSVs) are size-capped; CSV import specifically
  caps at 5,000 data rows and 5MB to bound memory/time on a shared host.
- All money fields are `DECIMAL(15,2)` — never `FLOAT`/`DOUBLE`, including
  every new column (`amount_due`, `amount_paid`, `penalty_amount`, etc.).
- `loan_audit_logs` is designed insert-only: grant your app's MySQL user
  `INSERT`/`SELECT` only on that table in production.
- Disbursement and payment-recording role checks are enforced server-side
  in `api/process_loan.php`, matching the same pattern as loan approvals
  — not just hidden buttons in the UI.

## 7. Still worth doing before real production use

- **Payment ledger**: see §4 — still the biggest structural simplification
  in this build. v3.1 added duplicate-payment protection and an audit-log
  entry per payment, which closes the most urgent gaps, but a full
  transaction-level ledger is still future work if you need it.
- **Audit trail on settings/account changes**: `system_settings` and
  `users` both track `updated_by`/`updated_at` for the *last* change, but
  not a full history of every change the way `loan_audit_logs` does for
  loans and (as of v3.1) repayments.
- **Rate-limit** `login.php` / `forgot_password.php` at the network layer
  too (fail2ban / reverse proxy), not just the app-level lockout.
- **CSV import**: currently maps "Employment Status" only through the
  bulk-import path, not the manual `customers.php` intake form (which
  has no such field). Worth reconciling if that data matters for KYC.
  Also not wrapped in a transaction (each row commits independently), so
  a mid-file failure leaves a partial import rather than an atomic
  all-or-nothing one.

## 8. v3.1 hardening pass — what changed and why

A verification pass over v3 found and fixed several real issues before
declaring the financial logic stable. Summarized here; see the delivered
verification report for full detail (severity, file, root cause, fix).

**Duplicate-payment protection** (Critical). Row-level locking already
prevented a *concurrent* double-charge, but not a genuine duplicate
submission (double-click, retried request) arriving as two separate,
sequential, individually-valid transactions. Fixed with a client-generated
idempotency key per rendered "Record Payment" action (`payment_idempotency_keys`
table — additive, justified as the one schema change genuinely required to
solve this correctly). A second submission with the same key is recognized
and short-circuited rather than applied twice; a failed attempt (e.g.
overpayment rejected) does *not* consume the key, so retrying after fixing
the amount still works.

**Audit coverage gap** (High). Recording a payment previously updated
`loan_repayments` only, with zero trace in the immutable `loan_audit_logs`
ledger — meaning approval history was tamper-evident but money movement
wasn't. `loan_audit_logs.action_taken` gained `PAYMENT` as a sixth value
(additive `ENUM` widen, non-destructive); every real (non-duplicate)
payment now writes an entry there too.

**Transaction safety**: `refreshOverdueStatuses()`'s two `UPDATE`
statements are now wrapped in an explicit transaction for correctness
discipline (they were already individually atomic and self-healing on
retry, so this closes a theoretical ambiguity rather than a live bug).

**Notification-after-commit consistency**: the same fix applied to
`RepaymentService` during v3 verification (calling a notifier *inside* the
same try/catch as the transaction meant a notification failure would
attempt an invalid `rollBack()` on an already-committed transaction) is
now also applied to all five `LoanWorkflow` methods that had the identical
pattern since v1/v2 (`submitNewLoan`, `approve`'s `transitionForward`,
`returnLoan`, `reject`, `resubmit`).

**Automated financial tests**: `tests/` — a dependency-free harness (no
PHPUnit/Composer, runs on bare PHP CLI) covering the amortization math,
the full approval lifecycle including Board routing and segregation of
duties, and the repayment/overdue/duplicate-payment logic end to end
against a real database with self-cleaning fixtures. See `tests/README.md`
for exactly what's covered and what still needs manual/live verification.

**Payment-ledger architecture** (Medium, assessed not implemented): the
current one-row-per-installment model (mutated as payments arrive) is
sufficient for everything in this build, including the new duplicate
protection, but a bank wanting a full per-transaction payment history
(not just a running total) would need a dedicated ledger table — see §4
and §7. Not built now per the explicit "no major new features" scope for
this pass.
