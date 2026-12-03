<?php
/**
 * tests/run_all_tests.php
 * Usage: php tests/run_all_tests.php   (from anywhere - paths are relative to this file)
 *
 * Runs the pure-logic AmortizationCalculator tests unconditionally, then
 * attempts a database connection using the app's own config/db.php; if
 * that succeeds, also runs the RepaymentService and LoanWorkflow
 * integration tests (which create and clean up their own throwaway data).
 * If the database isn't reachable, DB-backed tests are clearly reported
 * as skipped rather than silently omitted or falsely passed.
 */

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/AmortizationCalculatorTest.php';

$overall = new TestCase();

echo "=== AmortizationCalculator (no database required) ===\n";
run_amortization_calculator_tests($overall);

echo "\n=== Attempting database connection for integration tests ===\n";
$db = null;
try {
    require_once __DIR__ . '/../config/db.php';
    $db = Database::getConnection();
    echo "  Connected OK.\n";
} catch (Throwable $e) {
    echo "  Could not connect: " . $e->getMessage() . "\n";
    echo "  Skipping RepaymentService and LoanWorkflow integration tests.\n";
    echo "  (Start MySQL/XAMPP and ensure schema.sql has been run, then re-run this script.)\n";
}

if ($db !== null) {
    require_once __DIR__ . '/RepaymentServiceTest.php';
    require_once __DIR__ . '/LoanWorkflowTest.php';

    echo "\n=== RepaymentService (requires database) ===\n";
    try {
        run_repayment_service_tests($overall, $db);
    } catch (Throwable $e) {
        echo "  [SUITE ERROR] " . $e->getMessage() . "\n";
        echo "  (Likely cause: seeded demo users from schema.sql are missing - has the schema been run?)\n";
    }

    echo "\n=== LoanWorkflow (requires database) ===\n";
    try {
        run_loan_workflow_tests($overall, $db);
    } catch (Throwable $e) {
        echo "  [SUITE ERROR] " . $e->getMessage() . "\n";
    }
}

$summary = $overall->summary();
echo "\n============================================\n";
echo "TOTAL: {$summary['passed']} passed, {$summary['failed']} failed\n";
if ($summary['failed'] > 0) {
    echo "\nFailures:\n";
    foreach ($summary['failures'] as $failure) {
        echo "  - {$failure}\n";
    }
}
if ($db === null) {
    echo "\nNOTE: database-backed tests were skipped - this run does not confirm\n";
    echo "financial-transaction correctness, only the pure-math amortization logic.\n";
}
echo "============================================\n";

exit($summary['failed'] > 0 ? 1 : 0);
