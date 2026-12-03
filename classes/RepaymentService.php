<?php
/**
 * classes/RepaymentService.php
 *
 * Everything downstream of loan approval: disbursement, the generated
 * repayment schedule, payment recording, and the overdue/penalty logic
 * that reads its two knobs (grace_period_days, overdue_penalty_rate_percent)
 * from system_settings via SettingsService rather than hard-coding them.
 *
 * Simplification worth knowing about: each installment is ONE row that
 * gets mutated as payments come in (amount_paid accumulates), not an
 * append-only ledger of individual payment transactions. That's enough
 * to drive the KPIs and overdue logic here, but if you need a full
 * transaction-level payment history later, that's a bigger change -
 * see the README.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/AmortizationCalculator.php';
require_once __DIR__ . '/SettingsService.php';
require_once __DIR__ . '/NotificationService.php';

class RepaymentServiceException extends Exception {}

class RepaymentService
{
    private PDO $db;
    private SettingsService $settings;
    private NotificationService $notifier;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
        $this->settings = new SettingsService($this->db);
        $this->notifier = new NotificationService($this->db);
    }

    // =========================================================================
    // Disbursement
    // =========================================================================

    public function disburse(int $loanId, int $userId, string $comments): array
    {
        if (trim($comments) === '') {
            throw new RepaymentServiceException('Disbursement notes are required.');
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT * FROM loans WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $loanId]);
            $loan = $stmt->fetch();
            if (!$loan) {
                throw new RepaymentServiceException('Loan not found.');
            }
            if ($loan['status'] !== 'APPROVED') {
                throw new RepaymentServiceException('Only an approved loan can be disbursed.');
            }
            if ($loan['disbursed_at'] !== null) {
                throw new RepaymentServiceException('This loan has already been disbursed.');
            }

            $schedule = AmortizationCalculator::schedule(
                (float) $loan['principal_amount'],
                (float) $loan['interest_rate'],
                (int) $loan['duration_months']
            );

            $disbursedAt = date('Y-m-d H:i:s');
            $this->db->prepare(
                'UPDATE loans SET disbursed_at = :now, disbursed_by = :uid,
                    total_interest_expected = :ti, total_repayment_expected = :tr, monthly_installment = :mi
                 WHERE id = :id'
            )->execute([
                'now' => $disbursedAt,
                'uid' => $userId,
                'ti'  => $schedule['total_interest'],
                'tr'  => $schedule['total_repayment'],
                'mi'  => $schedule['monthly_installment'],
                'id'  => $loanId,
            ]);

            $insertRow = $this->db->prepare(
                'INSERT INTO loan_repayments
                    (loan_id, installment_number, due_date, principal_due, interest_due, amount_due)
                 VALUES (:loan_id, :num, :due_date, :principal, :interest, :amount)'
            );
            foreach ($schedule['rows'] as $row) {
                $dueDate = date('Y-m-d', strtotime($disbursedAt . " +{$row['period']} months"));
                $insertRow->execute([
                    'loan_id'   => $loanId,
                    'num'       => $row['period'],
                    'due_date'  => $dueDate,
                    'principal' => $row['principal_portion'],
                    'interest'  => $row['interest_portion'],
                    'amount'    => $row['installment'],
                ]);
            }

            $this->db->prepare(
                'INSERT INTO loan_audit_logs (loan_id, action_by_user_id, action_by_role, action_taken, previous_status, new_status, comments)
                 SELECT :loan_id, :uid, role, \'DISBURSE\', \'APPROVED\', \'DISBURSED\', :comments FROM users WHERE id = :uid'
            )->execute(['loan_id' => $loanId, 'uid' => $userId, 'comments' => trim($comments)]);

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // Notification failures must never look like the disbursement itself failed -
        // the transaction above already committed successfully at this point.
        try {
            $this->notifier->notifyUser(
                (int) $loan['created_by'],
                "Loan {$loan['loan_reference']} has been disbursed",
                "Disbursement of GHS " . number_format((float) $loan['principal_amount'], 2)
                    . " has been recorded. The repayment schedule is now active.",
                $loanId
            );
        } catch (Throwable $e) {
            error_log('Disbursement notification failed (disbursement itself succeeded): ' . $e->getMessage());
        }

        return $this->getScheduleForLoan($loanId);
    }

    // =========================================================================
    // Repayment schedule / payments
    // =========================================================================

    public function getScheduleForLoan(int $loanId): array
    {
        $this->refreshOverdueStatuses($loanId);

        $stmt = $this->db->prepare(
            'SELECT r.*, u.full_name AS recorded_by_name
             FROM loan_repayments r LEFT JOIN users u ON u.id = r.recorded_by
             WHERE r.loan_id = :loan_id ORDER BY r.installment_number ASC'
        );
        $stmt->execute(['loan_id' => $loanId]);
        $rows = $stmt->fetchAll();

        $totalDue = 0.0;
        $totalPaid = 0.0;
        $overdueBalance = 0.0;
        $overdueCount = 0;
        foreach ($rows as $row) {
            $totalDue += (float) $row['amount_due'] + (float) $row['penalty_amount'];
            $totalPaid += (float) $row['amount_paid'];
            if ($row['status'] === 'OVERDUE') {
                $overdueCount++;
                $overdueBalance += (float) $row['amount_due'] + (float) $row['penalty_amount'] - (float) $row['amount_paid'];
            }
        }

        return [
            'rows' => $rows,
            'summary' => [
                'total_due'        => round($totalDue, 2),
                'total_paid'       => round($totalPaid, 2),
                'outstanding'      => round($totalDue - $totalPaid, 2),
                'overdue_count'    => $overdueCount,
                'overdue_balance'  => round($overdueBalance, 2),
                'fully_repaid'     => count($rows) > 0 && count(array_filter($rows, fn($r) => $r['status'] === 'PAID')) === count($rows),
            ],
        ];
    }

    /**
     * @param string|null $idempotencyKey Client-generated per rendered "Record"
     *   action. A second submission with the same key is recognized as a
     *   duplicate and short-circuited rather than applied twice - see the
     *   payment_idempotency_keys table comment in schema.sql.
     */
    public function recordPayment(
        int $repaymentId,
        float $amountPaid,
        string $paidDate,
        int $userId,
        ?string $idempotencyKey = null
    ): array {
        if ($amountPaid <= 0) {
            throw new RepaymentServiceException('Payment amount must be greater than zero.');
        }

        $loanId = null;
        $isDuplicate = false;

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT * FROM loan_repayments WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $repaymentId]);
            $installment = $stmt->fetch();
            if (!$installment) {
                throw new RepaymentServiceException('Repayment installment not found.');
            }
            $loanId = (int) $installment['loan_id'];

            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                try {
                    $this->db->prepare(
                        'INSERT INTO payment_idempotency_keys (idempotency_key, repayment_id) VALUES (:key, :repayment_id)'
                    )->execute(['key' => $idempotencyKey, 'repayment_id' => $repaymentId]);
                } catch (PDOException $e) {
                    // SQLSTATE 23000 = integrity constraint violation - this exact
                    // key was already used, meaning this exact request was already
                    // processed. Anything else is a real error - rethrow it.
                    if ((string) $e->getCode() === '23000') {
                        $isDuplicate = true;
                    } else {
                        throw $e;
                    }
                }
            }

            if (!$isDuplicate) {
                $totalOwed = round((float) $installment['amount_due'] + (float) $installment['penalty_amount'], 2);
                $alreadyPaid = round((float) $installment['amount_paid'], 2);
                $remaining = round($totalOwed - $alreadyPaid, 2);

                if ($remaining <= 0) {
                    throw new RepaymentServiceException('This installment is already fully paid.');
                }
                // Small epsilon to tolerate float rounding noise, not to permit real overpayment.
                if ($amountPaid > $remaining + 0.01) {
                    throw new RepaymentServiceException(sprintf(
                        'Payment of GHS %.2f exceeds the outstanding balance for this installment (GHS %.2f remaining).',
                        $amountPaid,
                        $remaining
                    ));
                }

                $newAmountPaid = round($alreadyPaid + $amountPaid, 2);
                $newStatus = $newAmountPaid >= $totalOwed ? 'PAID' : 'PARTIAL';

                $this->db->prepare(
                    'UPDATE loan_repayments
                     SET amount_paid = :paid, status = :status, paid_date = :paid_date, recorded_by = :uid
                     WHERE id = :id'
                )->execute([
                    'paid'      => $newAmountPaid,
                    'status'    => $newStatus,
                    'paid_date' => $paidDate,
                    'uid'       => $userId,
                    'id'        => $repaymentId,
                ]);

                $this->writeAuditLog(
                    $loanId,
                    $userId,
                    'PAYMENT',
                    "INSTALLMENT_{$installment['installment_number']}:{$installment['status']}",
                    "INSTALLMENT_{$installment['installment_number']}:{$newStatus}",
                    sprintf(
                        'Payment of GHS %.2f recorded against installment #%d (new status: %s).',
                        $amountPaid,
                        $installment['installment_number'],
                        $newStatus
                    )
                );
            }

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        if ($isDuplicate) {
            return $this->getScheduleForLoan($loanId) + ['duplicate' => true];
        }

        // Notification failures must never look like the payment itself failed -
        // the transaction above already committed successfully at this point.
        try {
            $loanStmt = $this->db->prepare('SELECT loan_reference, created_by FROM loans WHERE id = :id');
            $loanStmt->execute(['id' => $loanId]);
            $loan = $loanStmt->fetch();
            if ($loan) {
                $this->notifier->notifyUser(
                    (int) $loan['created_by'],
                    "Payment recorded on {$loan['loan_reference']}",
                    "Installment #{$installment['installment_number']}: GHS " . number_format($amountPaid, 2) . ' recorded.',
                    $loanId
                );
            }
        } catch (Throwable $e) {
            error_log('Payment notification failed (payment itself succeeded): ' . $e->getMessage());
        }

        return $this->getScheduleForLoan($loanId) + ['duplicate' => false];
    }

    /**
     * Mirrors LoanWorkflow::writeAuditLog() - same insert-only ledger,
     * same SELECT-the-role-from-users-table convention so callers don't
     * need to separately look up and pass the acting user's role.
     */
    private function writeAuditLog(
        int $loanId,
        int $userId,
        string $action,
        string $previousStatus,
        string $newStatus,
        string $comments
    ): void {
        $this->db->prepare(
            'INSERT INTO loan_audit_logs (loan_id, action_by_user_id, action_by_role, action_taken, previous_status, new_status, comments)
             SELECT :loan_id, :uid, role, :action, :prev, :new, :comments FROM users WHERE id = :uid'
        )->execute([
            'loan_id'  => $loanId,
            'uid'      => $userId,
            'action'   => $action,
            'prev'     => $previousStatus,
            'new'      => $newStatus,
            'comments' => trim($comments),
        ]);
    }

    /**
     * Recalculates OVERDUE status and applies the penalty (once) for any
     * installment that's unpaid past the configured grace period. Called
     * lazily whenever repayment data is read rather than via a cron job.
     */
    public function refreshOverdueStatuses(?int $loanId = null): void
    {
        $graceDays = $this->settings->getInt('grace_period_days');
        $penaltyRate = $this->settings->getFloat('overdue_penalty_rate_percent');
        $loanFilter = $loanId !== null ? ' AND loan_id = :loan_id' : '';
        $params = $loanId !== null ? ['loan_id' => $loanId] : [];

        // Wrapped for correctness discipline even though each UPDATE is
        // individually atomic and the second is self-healing on a retry
        // (its WHERE clause doesn't depend on the first having run) - this
        // just removes any ambiguity about the two ever being observed
        // in a half-applied state.
        $this->db->beginTransaction();
        try {
            // Apply the penalty once, only to rows not yet flagged with one.
            $penaltyStmt = $this->db->prepare(
                "UPDATE loan_repayments
                 SET penalty_amount = ROUND(amount_due * :rate / 100, 2)
                 WHERE status IN ('PENDING','PARTIAL')
                   AND amount_paid < amount_due
                   AND due_date < DATE_SUB(CURDATE(), INTERVAL :grace DAY)
                   AND penalty_amount = 0.00
                   {$loanFilter}"
            );
            $penaltyStmt->execute($params + ['rate' => $penaltyRate, 'grace' => $graceDays]);

            $statusStmt = $this->db->prepare(
                "UPDATE loan_repayments
                 SET status = 'OVERDUE'
                 WHERE status IN ('PENDING','PARTIAL')
                   AND amount_paid < (amount_due + penalty_amount)
                   AND due_date < DATE_SUB(CURDATE(), INTERVAL :grace DAY)
                   {$loanFilter}"
            );
            $statusStmt->execute($params + ['grace' => $graceDays]);

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // =========================================================================
    // Executive dashboard aggregates
    // =========================================================================

    public function getPortfolioKpis(): array
    {
        $this->refreshOverdueStatuses();

        $totalDisbursed = (float) $this->db->query(
            'SELECT COALESCE(SUM(principal_amount), 0) FROM loans WHERE disbursed_at IS NOT NULL'
        )->fetchColumn();

        $totalExpectedInterest = (float) $this->db->query(
            'SELECT COALESCE(SUM(total_interest_expected), 0) FROM loans WHERE disbursed_at IS NOT NULL'
        )->fetchColumn();

        $totalCollected = (float) $this->db->query(
            'SELECT COALESCE(SUM(amount_paid), 0) FROM loan_repayments'
        )->fetchColumn();

        $overdueBalance = (float) $this->db->query(
            "SELECT COALESCE(SUM(amount_due + penalty_amount - amount_paid), 0) FROM loan_repayments WHERE status = 'OVERDUE'"
        )->fetchColumn();

        return [
            'total_disbursed'          => round($totalDisbursed, 2),
            'total_expected_interest'  => round($totalExpectedInterest, 2),
            'total_collected'          => round($totalCollected, 2),
            'overdue_balance'          => round($overdueBalance, 2),
        ];
    }

    /** Loan Portfolio Health: Pending Approval / Performing-Active / Overdue / Fully Repaid. */
    public function getPortfolioHealthBuckets(): array
    {
        $this->refreshOverdueStatuses();

        $pendingApproval = (int) $this->db->query(
            "SELECT COUNT(*) FROM loans WHERE status = 'PENDING'"
        )->fetchColumn();

        $overdue = (int) $this->db->query(
            "SELECT COUNT(DISTINCT loan_id) FROM loan_repayments WHERE status = 'OVERDUE'"
        )->fetchColumn();

        $fullyRepaid = (int) $this->db->query(
            "SELECT COUNT(*) FROM loans l
             WHERE l.disbursed_at IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM loan_repayments r WHERE r.loan_id = l.id AND r.status != 'PAID')"
        )->fetchColumn();

        // Approved (disbursed or not) minus overdue minus fully repaid = performing/active.
        $approvedTotal = (int) $this->db->query(
            "SELECT COUNT(*) FROM loans WHERE status = 'APPROVED'"
        )->fetchColumn();
        $performingActive = max(0, $approvedTotal - $overdue - $fullyRepaid);

        return [
            'pending_approval'  => $pendingApproval,
            'performing_active' => $performingActive,
            'overdue'           => $overdue,
            'fully_repaid'      => $fullyRepaid,
        ];
    }

    /** Monthly disbursement vs. repayment collection, most recent N months. */
    public function getMonthlyTrends(int $months = 6): array
    {
        $disbursed = $this->db->prepare(
            "SELECT DATE_FORMAT(disbursed_at, '%Y-%m') AS ym, SUM(principal_amount) AS total
             FROM loans
             WHERE disbursed_at IS NOT NULL AND disbursed_at >= DATE_SUB(CURDATE(), INTERVAL :months MONTH)
             GROUP BY ym"
        );
        $disbursed->execute(['months' => $months]);
        $disbursedByMonth = array_column($disbursed->fetchAll(), 'total', 'ym');

        $collected = $this->db->prepare(
            "SELECT DATE_FORMAT(paid_date, '%Y-%m') AS ym, SUM(amount_paid) AS total
             FROM loan_repayments
             WHERE paid_date IS NOT NULL AND paid_date >= DATE_SUB(CURDATE(), INTERVAL :months MONTH)
             GROUP BY ym"
        );
        $collected->execute(['months' => $months]);
        $collectedByMonth = array_column($collected->fetchAll(), 'total', 'ym');

        $result = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $ym = date('Y-m', strtotime("-{$i} months"));
            $result[] = [
                'label'     => date('M Y', strtotime($ym . '-01')),
                'disbursed' => round((float) ($disbursedByMonth[$ym] ?? 0), 2),
                'collected' => round((float) ($collectedByMonth[$ym] ?? 0), 2),
            ];
        }
        return $result;
    }

    /** Total capital disbursed per branch. */
    public function getBranchDistribution(): array
    {
        $stmt = $this->db->query(
            "SELECT branch_name, SUM(principal_amount) AS total
             FROM loans WHERE disbursed_at IS NOT NULL
             GROUP BY branch_name ORDER BY total DESC"
        );
        return $stmt->fetchAll();
    }
}
