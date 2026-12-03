<?php
/**
 * tests/LoanWorkflowTest.php
 * Requires a live database - see the header comment in RepaymentServiceTest.php,
 * whose fixture class this file reuses.
 */

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/RepaymentServiceTest.php'; // reuses RepaymentTestFixture + fixture_create_approved_loan
require_once __DIR__ . '/../classes/LoanWorkflow.php';

function run_loan_workflow_tests(TestCase $t, PDO $db): void
{
    $workflow = new LoanWorkflow($db);

    $t->run('negative interest rate is rejected', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $t->assertThrows(function () use ($fx, $workflow) {
                $workflow->submitNewLoan([
                    'customer_id' => $fx->customerId, 'principal_amount' => 1000, 'interest_rate' => -5,
                    'duration_months' => 12, 'loan_purpose' => 'Test', 'collateral_description' => '',
                    'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
                ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            }, LoanWorkflowException::class);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('interest rate over 100% is rejected', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $t->assertThrows(function () use ($fx, $workflow) {
                $workflow->submitNewLoan([
                    'customer_id' => $fx->customerId, 'principal_amount' => 1000, 'interest_rate' => 150,
                    'duration_months' => 12, 'loan_purpose' => 'Test', 'collateral_description' => '',
                    'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
                ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            }, LoanWorkflowException::class);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('zero-month duration is rejected (guards the amortization division-by-zero path)', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $t->assertThrows(function () use ($fx, $workflow) {
                $workflow->submitNewLoan([
                    'customer_id' => $fx->customerId, 'principal_amount' => 1000, 'interest_rate' => 10,
                    'duration_months' => 0, 'loan_purpose' => 'Test', 'collateral_description' => '',
                    'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
                ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            }, LoanWorkflowException::class);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('duration over 360 months is rejected', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $t->assertThrows(function () use ($fx, $workflow) {
                $workflow->submitNewLoan([
                    'customer_id' => $fx->customerId, 'principal_amount' => 1000, 'interest_rate' => 10,
                    'duration_months' => 361, 'loan_purpose' => 'Test', 'collateral_description' => '',
                    'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
                ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            }, LoanWorkflowException::class);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('a genuine 0%-interest loan is accepted (service layer, not blocked like the old API empty() bug)', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loan = $workflow->submitNewLoan([
                'customer_id' => $fx->customerId, 'principal_amount' => 1000, 'interest_rate' => 0,
                'duration_months' => 5, 'loan_purpose' => 'Test', 'collateral_description' => '',
                'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
            ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            $fx->trackLoan((int) $loan['id']);
            $t->assertEquals(0, $loan['interest_rate']);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('full approval chain reaches APPROVED for a loan at/under the board threshold', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loanId = fixture_create_approved_loan($fx, $workflow, 15000, 24, 12);
            $loan = $workflow->getLoanById($loanId);
            $t->assertEquals('APPROVED', $loan['status']);
            $t->assertEquals(0, $loan['requires_board_approval']);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('a loan over the board threshold routes to BOARD_OF_DIRECTORS after CEO approval, not straight to APPROVED', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loan = $workflow->submitNewLoan([
                'customer_id' => $fx->customerId, 'principal_amount' => 75000, 'interest_rate' => 22.5,
                'duration_months' => 36, 'loan_purpose' => 'Test', 'collateral_description' => '',
                'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
            ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            $loanId = (int) $loan['id'];
            $fx->trackLoan($loanId);

            foreach (['BRANCH_MANAGER', 'HO_CREDIT_OFFICER', 'RISK_COMPLIANCE', 'CEO'] as $role) {
                $workflow->approve($loanId, $fx->usersByRole[$role]['id'], $role, 'Test approval.');
            }
            $afterCeo = $workflow->getLoanById($loanId);
            $t->assertEquals('PENDING', $afterCeo['status'], 'Should still be PENDING, routed to the Board, not finalized');
            $t->assertEquals('BOARD_OF_DIRECTORS', $afterCeo['current_stage_role']);

            $workflow->approve($loanId, $fx->usersByRole['BOARD_OF_DIRECTORS']['id'], 'BOARD_OF_DIRECTORS', 'Board approval.');
            $final = $workflow->getLoanById($loanId);
            $t->assertEquals('APPROVED', $final['status']);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('rejection is terminal - no further approve/return is possible', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loan = $workflow->submitNewLoan([
                'customer_id' => $fx->customerId, 'principal_amount' => 1000, 'interest_rate' => 10,
                'duration_months' => 6, 'loan_purpose' => 'Test', 'collateral_description' => '',
                'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
            ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            $loanId = (int) $loan['id'];
            $fx->trackLoan($loanId);

            $workflow->reject($loanId, $fx->usersByRole['BRANCH_MANAGER']['id'], 'BRANCH_MANAGER', 'High risk, rejecting.');
            $rejected = $workflow->getLoanById($loanId);
            $t->assertEquals('REJECTED', $rejected['status']);

            $t->assertThrows(function () use ($workflow, $loanId, $fx) {
                $workflow->approve($loanId, $fx->usersByRole['BRANCH_MANAGER']['id'], 'BRANCH_MANAGER', 'Should not be possible.');
            }, LoanWorkflowException::class);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('a user cannot approve a loan sitting in a different role\'s queue (segregation of duties)', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loan = $workflow->submitNewLoan([
                'customer_id' => $fx->customerId, 'principal_amount' => 1000, 'interest_rate' => 10,
                'duration_months' => 6, 'loan_purpose' => 'Test', 'collateral_description' => '',
                'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
            ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            $loanId = (int) $loan['id'];
            $fx->trackLoan($loanId);

            // Loan is sitting in BRANCH_MANAGER's queue - CEO must not be able to act on it yet.
            $t->assertThrows(function () use ($workflow, $loanId, $fx) {
                $workflow->approve($loanId, $fx->usersByRole['CEO']['id'], 'CEO', 'Out of turn.');
            }, LoanWorkflowException::class);
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('return moves exactly one stage back, and resubmit moves forward again', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loan = $workflow->submitNewLoan([
                'customer_id' => $fx->customerId, 'principal_amount' => 1000, 'interest_rate' => 10,
                'duration_months' => 6, 'loan_purpose' => 'Test', 'collateral_description' => '',
                'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
            ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            $loanId = (int) $loan['id'];
            $fx->trackLoan($loanId);

            $workflow->approve($loanId, $fx->usersByRole['BRANCH_MANAGER']['id'], 'BRANCH_MANAGER', 'Forward to HOC.');
            $atHoc = $workflow->getLoanById($loanId);
            $t->assertEquals('HO_CREDIT_OFFICER', $atHoc['current_stage_role']);

            $workflow->returnLoan($loanId, $fx->usersByRole['HO_CREDIT_OFFICER']['id'], 'HO_CREDIT_OFFICER', 'Missing documents, returning.');
            $backAtBm = $workflow->getLoanById($loanId);
            $t->assertEquals('BRANCH_MANAGER', $backAtBm['current_stage_role'], 'Return should go exactly one step back, not to the origin');

            $workflow->returnLoan($loanId, $fx->usersByRole['BRANCH_MANAGER']['id'], 'BRANCH_MANAGER', 'Returning to originator.');
            $backAtBco = $workflow->getLoanById($loanId);
            $t->assertEquals('BRANCH_CREDIT_OFFICER', $backAtBco['current_stage_role']);

            $workflow->resubmit($loanId, $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Corrected and resubmitting.');
            $afterResubmit = $workflow->getLoanById($loanId);
            $t->assertEquals('BRANCH_MANAGER', $afterResubmit['current_stage_role'], 'Resubmit should push forward to Branch Manager again');
        } finally {
            $fx->cleanup();
        }
    });

    $t->run('SYSTEM_ADMIN can never action a loan approval, even if somehow routed to them', function (TestCase $t) use ($db, $workflow) {
        $fx = new RepaymentTestFixture($db);
        try {
            $loan = $workflow->submitNewLoan([
                'customer_id' => $fx->customerId, 'principal_amount' => 1000, 'interest_rate' => 10,
                'duration_months' => 6, 'loan_purpose' => 'Test', 'collateral_description' => '',
                'branch_name' => $fx->usersByRole['BRANCH_CREDIT_OFFICER']['branch_name'],
            ], $fx->usersByRole['BRANCH_CREDIT_OFFICER']['id'], 'Test');
            $loanId = (int) $loan['id'];
            $fx->trackLoan($loanId);

            $adminStmt = $db->prepare("SELECT id FROM users WHERE username = 'admin'");
            $adminStmt->execute();
            $adminId = (int) $adminStmt->fetchColumn();

            $t->assertThrows(function () use ($workflow, $loanId, $adminId) {
                $workflow->approve($loanId, $adminId, 'SYSTEM_ADMIN', 'Should never be allowed.');
            }, LoanWorkflowException::class);
        } finally {
            $fx->cleanup();
        }
    });
}
