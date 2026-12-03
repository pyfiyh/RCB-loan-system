# Tests

No PHPUnit, no Composer, no network required — this environment has no
package-manager access, and the whole point is that these tests run on
the exact same bare PHP install the app itself runs on.

## Running

```
php tests/run_all_tests.php
```

From any directory — paths inside the runner are relative to the file
itself. Requires PHP CLI (bundled with XAMPP: usually
`C:\xampp\php\php.exe tests\run_all_tests.php`).

## What runs, and when

- **`AmortizationCalculatorTest.php`** — pure math, no database. Always runs.
- **`RepaymentServiceTest.php`** and **`LoanWorkflowTest.php`** — require a
  live MySQL/MariaDB connection (via this project's own `config/db.php`)
  and the seeded demo accounts from `schema.sql` (`ama.owusu`,
  `kojo.mensah`, `efua.asante`, `yaw.boateng`, `abena.darko`, `kwame.addo`,
  `admin`). The runner attempts a connection first; if it fails, these
  suites are clearly reported as **skipped**, not silently omitted or
  falsely marked passing.

## What the DB-backed tests actually do

Each test creates a real throwaway customer and one or more real loans,
drives them through the actual `LoanWorkflow`/`RepaymentService` classes
— the same code path the app itself uses, not mocks — and deletes
everything it created in a `finally` block (FK-safe delete order), so
tests are safe to run repeatedly.

**This means real writes against whatever database `config/db.php`
points to.** Point it at a dev/test copy, not production data, before
running this suite. Cleanup is best-effort (a `finally` block), not a
transaction rollback — if PHP itself crashes mid-test (not a normal
assertion failure, which is caught), a stray `TEST-xxxxx` customer could
be left behind; safe to delete manually if you ever see one.

## Coverage map (what's tested vs. what still needs judgment)

| Verified by these tests | Not covered here |
|---|---|
| Amortization math (rounding, zero-balance finish, 0%-interest, long-duration drift) | Real concurrent-request races (needs two live DB connections firing simultaneously, not scriptable in a single-threaded PHP CLI run) |
| Full 4-role + Board approval chain reaches APPROVED correctly | UI-level behavior (button states, modal rendering) |
| Board routing threshold (>50,000 GHS) | The `empty()`-treats-`"0"`-as-empty fix in `api/process_loan.php` specifically — these tests call `LoanWorkflow` directly, not over HTTP, so they confirm the *service layer* accepts 0%-interest correctly but don't exercise the API's `$_POST` handling. Worth a manual browser check. |
| Return-moves-exactly-one-stage / resubmit / reject-is-terminal | Notification delivery content (only that a failure there can't break the underlying transaction — see `LoanWorkflow`/`RepaymentService`'s split try/catch) |
| Segregation of duties (wrong-role and SYSTEM_ADMIN blocked) | Session/CSRF/auth layer (these are PHP-class-level tests, no HTTP request goes through `config/session.php`) |
| 200+300+600 repayment trace reaching exactly zero outstanding | CSV import correctness |
| Overpayment rejection, payment-on-fully-paid-installment rejection | Staff account management (`admin_users.php`) |
| Duplicate-payment idempotency (same key = no-op, different key = real payment, failed attempt doesn't burn the key) | |
| Overdue grace-period boundary (exactly at boundary vs. one day past) | |
| Fully-paid installment can never become OVERDUE, even with a backdated due date | |
| Penalty-outstanding-but-base-paid still reads OVERDUE (the v3 verification-pass bug fix) | |
| Disbursement writes exactly one audit entry and can't be repeated | |
| A real payment writes exactly one `PAYMENT` audit entry | |

If you add a new financial rule to `RepaymentService` or `LoanWorkflow`,
add a test in the matching file following the existing
`RepaymentTestFixture` pattern rather than writing one-off manual checks.
