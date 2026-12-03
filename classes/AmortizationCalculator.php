<?php
/**
 * classes/AmortizationCalculator.php
 * Pure calculation, no DB - reused by api/process_loan.php's live
 * calculator and by offer_letter.php's printed repayment schedule so the
 * two never drift apart.
 */

declare(strict_types=1);

class AmortizationCalculator
{
    /**
     * Reducing-balance (declining balance) monthly amortization schedule.
     * Rounds to the cedi pesewa (2 dp) on every row so the schedule always
     * foots to the correct total, with the final period absorbing any
     * residual rounding so the balance lands at exactly 0.00.
     */
    public static function schedule(float $principal, float $annualRatePercent, int $months): array
    {
        $monthlyRate = ($annualRatePercent / 100) / 12;
        $balance = $principal;

        if ($monthlyRate == 0.0) {
            $monthlyInstallment = $principal / $months;
        } else {
            $monthlyInstallment = $principal *
                ($monthlyRate * (1 + $monthlyRate) ** $months) /
                ((1 + $monthlyRate) ** $months - 1);
        }

        $rows = [];
        $totalInterest = 0.0;

        for ($period = 1; $period <= $months; $period++) {
            $interestPortion = round($balance * $monthlyRate, 2);
            $principalPortion = round($monthlyInstallment - $interestPortion, 2);

            if ($period === $months) {
                $principalPortion = round($balance, 2);
            }

            $balance = round($balance - $principalPortion, 2);
            $totalInterest += $interestPortion;

            $rows[] = [
                'period'            => $period,
                'installment'       => round($principalPortion + $interestPortion, 2),
                'principal_portion' => $principalPortion,
                'interest_portion'  => $interestPortion,
                'balance'           => max($balance, 0.00),
            ];
        }

        return [
            'monthly_installment' => round($monthlyInstallment, 2),
            'total_interest'      => round($totalInterest, 2),
            'total_repayment'     => round($principal + $totalInterest, 2),
            'rows'                => $rows,
        ];
    }
}
