<?php
/**
 * tests/RepaymentServiceTest.php
 *
 * Requires a live MySQL/MariaDB connection using this project's own
 * config/db.php and the seeded demo accounts from schema.sql (ama.owusu,
 * kojo.mensah, efua.asante, yaw.boateng, abena.darko, kwame.addo). It
 * creates a throwaway test customer and one or more real loans, drives
 * them through the actual LoanWorkflow/RepaymentService classes exactly
 * as the app does (not mocks), and deletes everything it created in a
 * finally block - safe to run repeatedly, but this is still real writes
 * against whatever database config/db.php points to. Do not point this
 * at a production database.
 */

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../classes/LoanWorkflow.php';
require_once __DIR__ . '/../classes/RepaymentService.php';

/**
 * Creates one throwaway customer + tracks every loan created against it,
 * and deletes all of it (FK-safe order) when done.
 */
class RepaymentTestFixture
{
    public PDO $db;
    public int $customerId;
    public array $loanIds = [];
    /** @var array<string,array> role => ['id'=>int,'role'=>string,'branch_name'=>?string] */
    public array $usersByRole = [];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->loadSeededUsers();
        $this->createTestCustomer();
    }

    private function loadSeededUsers(): void
    {
        $usernames = [
            'BRANCH_CREDIT_OFFICER' => 'ama.owusu',
            'BRANCH_MANAGER'        => 'kojo.mensah',
            'HO_CREDIT_OFFICER'     => 'efua.asante',
            'RISK_COMPLIANCE'       => 'yaw.boateng',
            'CEO'                   => 'abena.darko',
            'BOARD_OF_DIRECTORS'    => 'kwame.addo',
        ];
        $stmt = $this->db->prepare('SELECT id, role, branch_name FROM users WHERE username = :u');
        foreach ($usernames as $role => $username) {
            $stmt->execute(['u' => $username]);
            $user = $stmt->fetch();
            if (!$user) {
                throw new RuntimeException(
                    "Seeded demo user '{$username}' not found - has schema.sql been run against this database?"
                );
            }
            $this->usersByRole[$role] = $user;
        }
    }

    private function createTestCustomer(): void
    {
        $suffix = uniqid();
        $stmt = $this->db->prepare(
            'INSERT INTO customers (customer_code, full_name, ghana_card_pin, phone_number, residential_address, branch_name, created_by)
             VALUES (:code, :name, :pin, :phone, :address, :branch, :created_by)'
        );
        $stmt->execute([
            'code'       => "TEST-{$suffix}",
            'name'       => 'Automated Test Customer',
            'pin'        => "TEST-PIN-{$suffix}",
            'phone'      => '0000000000',
            'address'    => 'Test address',
            'branch'     => $this->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
            'created_by' => $this->usersByRole['BRANCH_CREDIT_OFFICER']['id'],
        ]);
        $this->customerId = (int) $this->db->lastInsertId();
    }

    public function trackLoan(int $loanId): void
    {
        $this->loanIds[] = $loanId;
    }

    public function cleanup(): void
    {
        foreach ($this->loanIds as $loanId) {
            $this->db->prepare('DELETE FROM payment_idempotency_keys WHERE repayment_id IN (SELECT id FROM loan_repayments WHERE loan_id = :id)')->execute(['id' => $loanId]);
            $this->db->prepare('DELETE FROM loan_repayments WHERE loan_id = :id')->execute(['id' => $loanId]);
            $this->db->prepare('DELETE FROM notifications WHERE loan_id = :id')->execute(['id' => $loanId]);
            $this->db->prepare('DELETE FROM loan_audit_logs WHERE loan_id = :id')->execute(['id' => $loanId]);
            $this->db->prepare('DELETE FROM loans WHERE id = :id')->execute(['id' => $loanId]);
        }
        $this->db->prepare('DELETE FROM customers WHERE id = :id')->execute(['id' => $this->customerId]);
    }
}

/**
 * Submits a loan and advances it all the way to APPROVED (assumes principal
 * <= 50,000 so it never needs Board routing), returning the loan id.
 */
function fixture_create_approved_loan(RepaymentTestFixture $fx, LoanWorkflow $workflow, float $principal, float $rate, int $months): int
{
    $loan = $workflow->submitNewLoan([
        'customer_id'            => $fx->customerId,
        'principal_amount'       => $principal,
        'interest_rate'          => $rate,
        'duration_months'        => $months,
        'loan_purpose'           => 'Automated test',
        'collateral_description' => '',
        'branch_name'            => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
    ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Automated test submission.');
    $loanId = (int) $loan['id'];
    $fx->trackLoan($loanId);

    foreach (['BRANCH_MANAGER', 'HO_CREDIT_OFFICER', 'RISK_COMPLIANCE', 'CEO'] as $role) {
        $workflow->approve($loanId, $fx->usersByRole[$role]['id'], $role, 'Automated test approval.');
    }
    return $loanId;
}

function run_repayment_service_tests(TestCase $t, PDO $db): void
{
    $workflow = new LoanWorkflow($db);
    $repayments = new RepaymentService($db);

    $t->run('full repayment lifecycle reaches zero balance (task-spec trace: 1000 principal, payments of 200+300+600)', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $repaymentId = $schedule['rows'][0]['id'];
            $t->assertEquals(1100.00, $schedule['rows'][0]['amount_due'] + $schedule['rows'][0]['penalty_amount']);

            $repayments->recordPayment($repaymentId, 200, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);
            $after1 = $repayments->getScheduleForLoan($loanId);
            $t->assertEquals('PARTIAL', $after1['rows'][0]['status']);
            $t->assertEquals(900.00, $after1['summary']['outstanding']);

            $repayments->recordPayment($repaymentId, 300, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);
            $after2 = $repayments->getScheduleForLoan($loanId);
            $t->assertEquals(600.00, $after2['summary']['outstanding']);

            $repayments->recordPayment($repaymentId, 600, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);
            $final = $repayments->getScheduleForLoan($loanId);
            $t->assertEquals(0.00, $final['summary']['outstanding']);
            $t->assertTrue($final['summary']['fully_repaid'], 'Expected loan to be fully repaid after 200+300+600 = 1100');
            $t->assertEquals('PAID', $final['rows'][0]['status']);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('overpayment beyond outstanding balance is rejected, not silently accepted', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $repaymentId = $schedule['rows'][0]['id'];

            $repayments->recordPayment($repaymentId, 500, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);
            $t->assertThrows(function () use ($repayments, $repaymentId, $fx) {
                $repayments->recordPayment($repaymentId, 700, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);
            }, RepaymentServiceException::class, 'Expected overpayment to be rejected');

            $after = $repayments->getScheduleForLoan($loanId);
            $t->assertEquals(600.00, $after['summary']['outstanding']);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('payment against an already fully-paid installment is rejected', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $repaymentId = $schedule['rows'][0]['id'];

            $repayments->recordPayment($repaymentId, 1100, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);
            $t->assertThrows(function () use ($repayments, $repaymentId, $fx) {
                $repayments->recordPayment($repaymentId, 50, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);
            }, RepaymentServiceException::class, 'Expected a payment on a fully-paid installment to be rejected');
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('duplicate payment submission (same idempotency key) is a no-op, not double-applied', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $repaymentId = $schedule['rows'][0]['id'];
            $key = 'test-key-' . uniqid();

            $first = $repayments->recordPayment($repaymentId, 200, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], $key);
            $t->assertFalse($first['duplicate'] ?? false);
            $t->assertEquals(900.00, $first['summary']['outstanding']);

            $second = $repayments->recordPayment($repaymentId, 200, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], $key);
            $t->assertTrue($second['duplicate'] ?? false, 'Expected the second identical request to be flagged as a duplicate');
            $t->assertEquals(900.00, $second['summary']['outstanding'], 'Outstanding must not drop further - the duplicate must not have applied');
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('a different idempotency key on the same installment is treated as a genuinely new payment', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $repaymentId = $schedule['rows'][0]['id'];

            $repayments->recordPayment($repaymentId, 200, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'key-one-' . uniqid());
            $repayments->recordPayment($repaymentId, 200, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'key-two-' . uniqid());

            $after = $repayments->getScheduleForLoan($loanId);
            $t->assertEquals(700.00, $after['summary']['outstanding'], 'Two distinct payments of 200 each should both apply');
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('overdue detection respects the configured grace period boundary', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 3);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $graceDays = (int) ($db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'grace_period_days'")->fetchColumn() ?: 7);
            $firstRepaymentId = $schedule['rows'][0]['id'];

            $db->prepare('UPDATE loan_repayments SET due_date = DATE_SUB(CURDATE(), INTERVAL :g DAY) WHERE id = :id')
               ->execute(['g' => $graceDays, 'id' => $firstRepaymentId]);
            $repayments->refreshOverdueStatuses($loanId);
            $atBoundary = $db->prepare('SELECT status FROM loan_repayments WHERE id = :id');
            $atBoundary->execute(['id' => $firstRepaymentId]);
            $t->assertEquals('PENDING', $atBoundary->fetchColumn(), 'Exactly at the grace-period boundary should not be overdue yet');

            $db->prepare('UPDATE loan_repayments SET due_date = DATE_SUB(CURDATE(), INTERVAL :g DAY) WHERE id = :id')
               ->execute(['g' => $graceDays + 1, 'id' => $firstRepaymentId]);
            $repayments->refreshOverdueStatuses($loanId);
            $pastBoundary = $db->prepare('SELECT status, penalty_amount FROM loan_repayments WHERE id = :id');
            $pastBoundary->execute(['id' => $firstRepaymentId]);
            $row = $pastBoundary->fetch();
            $t->assertEquals('OVERDUE', $row['status']);
            $t->assertTrue((float) $row['penalty_amount'] > 0, 'Expected a penalty to be applied once past the grace period');
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('a fully-paid installment can never be flagged overdue, even with a backdated due date', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $repaymentId = $schedule['rows'][0]['id'];

            $repayments->recordPayment($repaymentId, 1100, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);
            $db->prepare('UPDATE loan_repayments SET due_date = DATE_SUB(CURDATE(), INTERVAL 90 DAY) WHERE id = :id')
               ->execute(['id' => $repaymentId]);

            $repayments->refreshOverdueStatuses($loanId);
            $stmt = $db->prepare('SELECT status FROM loan_repayments WHERE id = :id');
            $stmt->execute(['id' => $repaymentId]);
            $t->assertEquals('PAID', $stmt->fetchColumn(), 'A fully-paid installment must stay PAID regardless of due date');
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('an installment with an unpaid penalty (base paid, penalty outstanding) still shows as OVERDUE', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $repaymentId = $schedule['rows'][0]['id'];

            $graceDays = (int) ($db->query("SELECT setting_value FROM system_settings WHERE setting_key = 'grace_period_days'")->fetchColumn() ?: 7);
            $db->prepare('UPDATE loan_repayments SET due_date = DATE_SUB(CURDATE(), INTERVAL :g DAY) WHERE id = :id')
               ->execute(['g' => $graceDays + 5, 'id' => $repaymentId]);
            $repayments->refreshOverdueStatuses($loanId); // applies the penalty and flags OVERDUE

            $row = $db->prepare('SELECT amount_due FROM loan_repayments WHERE id = :id');
            $row->execute(['id' => $repaymentId]);
            $amountDue = (float) $row->fetchColumn();

            // Pay exactly the base amount_due, leaving the penalty unpaid.
            $repayments->recordPayment($repaymentId, $amountDue, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);

            $after = $db->prepare('SELECT status FROM loan_repayments WHERE id = :id');
            $after->execute(['id' => $repaymentId]);
            $t->assertEquals('OVERDUE', $after->fetchColumn(), 'An installment with an unpaid penalty must still read as OVERDUE, not PARTIAL');
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('disbursement writes an audit log entry and cannot be repeated on the same loan', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');

            $auditStmt = $db->prepare("SELECT COUNT(*) FROM loan_audit_logs WHERE loan_id = :id AND action_taken = 'DISBURSE'");
            $auditStmt->execute(['id' => $loanId]);
            $t->assertEquals(1, (int) $auditStmt->fetchColumn());

            $t->assertThrows(function () use ($repayments, $loanId, $fx) {
                $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Second attempt.');
            }, RepaymentServiceException::class, 'Expected a second disbursement attempt on the same loan to be rejected');
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('a real payment writes a PAYMENT audit log entry', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $repaymentId = $schedule['rows'][0]['id'];

            $repayments->recordPayment($repaymentId, 200, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id']);

            $auditStmt = $db->prepare("SELECT COUNT(*) FROM loan_audit_logs WHERE loan_id = :id AND action_taken = 'PAYMENT'");
            $auditStmt->execute(['id' => $loanId]);
            $t->assertEquals(1, (int) $auditStmt->fetchColumn());
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('a rejected duplicate-key attempt does not consume the key (retry after a real failure still works)', function (TestCase $t) use ($db, $workflow, $repayments) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 1000, 10, 1);
            $schedule = $repayments->disburse($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Disbursed for test.');
            $repaymentId = $schedule['rows'][0]['id'];
            $key = 'retry-key-' . uniqid();

            $t->assertThrows(function () use ($repayments, $repaymentId, $fx, $key) {
                $repayments->recordPayment($repaymentId, 5000, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], $key);
            }, RepaymentServiceException::class);

            $result = $repayments->recordPayment($repaymentId, 200, date('Y-m-d'), $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], $key);
            $t->assertFalse($result['duplicate'] ?? false, 'A retry after a validation failure must not be treated as a duplicate');
            $t->assertEquals(900.00, $result['summary']['outstanding']);
        } finally {
            $fx->cleanup();
        }
    });
}
