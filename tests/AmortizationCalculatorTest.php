<?php
/**
 * tests/AmortizationCalculatorTest.php
 * No database required - pure math. Run standalone with:
 *   php tests/AmortizationCalculatorTest.php
 * or as part of tests/run_all_tests.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/../classes/AmortizationCalculator.php';

function run_amortization_calculator_tests(TestCase $t): void
{
    $t->run('sum of principal portions equals the original principal', function (TestCase $t) {
        $result = AmortizationCalculator::schedule(15000, 24, 12);
        $sumPrincipal = round(array_sum(array_column($result['rows'], 'principal_portion')), 2);
        $t->assertEquals(15000.00, $sumPrincipal);
    });

    $t->run('final installment leaves exactly a zero balance (36-month loan)', function (TestCase $t) {
        $result = AmortizationCalculator::schedule(75000, 22.5, 36);
        $lastRow = end($result['rows']);
        $t->assertEquals(0.00, $lastRow['balance']);
    });

    $t->run('final installment leaves exactly a zero balance (360-month loan, tests long-run rounding drift)', function (TestCase $t) {
        $result = AmortizationCalculator::schedule(50000.01, 0.5, 360);
        $lastRow = end($result['rows']);
        $t->assertEquals(0.00, $lastRow['balance']);
        $sumPrincipal = round(array_sum(array_column($result['rows'], 'principal_portion')), 2);
        $t->assertEquals(50000.01, $sumPrincipal);
    });

    $t->run('0% interest loan produces zero total interest and equal installments', function (TestCase $t) {
        $result = AmortizationCalculator::schedule(1000, 0, 5);
        $t->assertEquals(0.00, $result['total_interest']);
        $t->assertEquals(200.00, $result['monthly_installment']);
        $t->assertEquals(1000.00, $result['total_repayment']);
    });

    $t->run('single-month loan produces exactly one installment equal to principal + interest', function (TestCase $t) {
        $result = AmortizationCalculator::schedule(1000, 12, 1);
        $t->assertSame(1, count($result['rows']));
        $t->assertEquals($result['total_repayment'], $result['rows'][0]['installment']);
        $t->assertEquals(0.00, $result['rows'][0]['balance']);
    });

    $t->run('sum of all installments equals total_repayment exactly (no rounding drift)', function (TestCase $t) {
        foreach ([[15000, 24, 12], [75000, 22.5, 36], [100, 24, 1], [50000.01, 0.5, 360]] as [$p, $r, $m]) {
            $result = AmortizationCalculator::schedule($p, $r, $m);
            $sumInstallments = round(array_sum(array_column($result['rows'], 'installment')), 2);
            $t->assertEquals($result['total_repayment'], $sumInstallments, "Mismatch for principal={$p} rate={$r} months={$m}");
        }
    });

    $t->run('installment count matches requested duration', function (TestCase $t) {
        $result = AmortizationCalculator::schedule(15000, 24, 12);
        $t->assertSame(12, count($result['rows']));
    });
}

// Allow running this file directly: php tests/AmortizationCalculatorTest.php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $t = new TestCase();
    echo "AmortizationCalculator tests\n";
    run_amortization_calculator_tests($t);
    $summary = $t->summary();
    echo "\n{$summary['passed']} passed, {$summary['failed']} failed\n";
    exit($summary['failed'] > 0 ? 1 : 0);
}
