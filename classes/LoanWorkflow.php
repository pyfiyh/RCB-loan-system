<?php
/**
 * classes/LoanWorkflow.php
 *
 * Finite State Machine governing the RCB loan approval pipeline.
 *
 * Stage order (index = seniority):
 *   0 BRANCH_CREDIT_OFFICER  -> originates / resubmits
 *   1 BRANCH_MANAGER
 *   2 HO_CREDIT_OFFICER
 *   3 RISK_COMPLIANCE
 *   4 CEO
 *   5 BOARD_OF_DIRECTORS     -> only reached if principal_amount > 50,000 GHS
 *
 * Rules enforced here:
 *   - APPROVE moves the loan exactly one stage forward (with the CEO's
 *     conditional branch to the Board for large loans).
 *   - RETURN moves the loan exactly one stage backward to the immediately
 *     preceding reviewer's queue.
 *   - REJECT is terminal from any stage.
 *   - Every transition writes an immutable row to loan_audit_logs inside
 *     the same DB transaction as the loan update (atomic - no orphaned
 *     audit entries, no un-logged state changes).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/NotificationService.php';

class LoanWorkflowException extends Exception {}

class LoanWorkflow
{
    /** @var string[] Ordered pipeline of reviewer roles */
    private const STAGE_ORDER = [
        'BRANCH_CREDIT_OFFICER',
        'BRANCH_MANAGER',
        'HO_CREDIT_OFFICER',
        'RISK_COMPLIANCE',
        'CEO',
        'BOARD_OF_DIRECTORS',
    ];

    /** Loans strictly greater than this amount (GHS) require Board approval */
    public const BOARD_THRESHOLD = 50000.00;

    private PDO $db;
    private NotificationService $notifier;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
        $this->notifier = new NotificationService($this->db);
    }

    // =====================================================================
    // PUBLIC WORKFLOW ACTIONS
    // =====================================================================

    /**
     * Originate a brand-new loan application. Always starts in the
     * BRANCH_CREDIT_OFFICER's own stage and is immediately submitted
     * forward to the Branch Manager's queue.
     *
     * @param array $data ['customer_id','principal_amount','interest_rate',
     *                     'duration_months','loan_purpose','collateral_description',
     *                     'branch_name']
     */
    public function submitNewLoan(array $data, int $userId, string $comments): array
    {
        $this->validateComments($comments);
        $this->validatePrincipal((float) $data['principal_amount']);
        $this->validateInterestRate((float) $data['interest_rate']);
        $this->validateDurationMonths((int) $data['duration_months']);

        $this->db->beginTransaction();
        try {
            $reference = $this->generateLoanReference();
            $principal = (float) $data['principal_amount'];
            $requiresBoard = $principal > self::BOARD_THRESHOLD ? 1 : 0;

            $stmt = $this->db->prepare(
                'INSERT INTO loans
                    (loan_reference, customer_id, principal_amount, interest_rate,
                     duration_months, loan_purpose, collateral_description, status,
                     current_stage_role, requires_board_approval, branch_name, created_by)
                 VALUES
                    (:ref, :customer_id, :principal, :rate, :duration, :purpose,
                     :collateral, \'PENDING\', :stage, :req_board, :branch, :created_by)'
            );
            $stmt->execute([
                'ref'         => $reference,
                'customer_id' => $data['customer_id'],
                'principal'   => $principal,
                'rate'        => $data['interest_rate'],
                'duration'    => $data['duration_months'],
                'purpose'     => $data['loan_purpose'],
                'collateral'  => $data['collateral_description'] ?? null,
                'stage'       => self::STAGE_ORDER[1], // BRANCH_MANAGER
                'req_board'   => $requiresBoard,
                'branch'      => $data['branch_name'],
                'created_by'  => $userId,
            ]);

            $loanId = (int) $this->db->lastInsertId();

            $this->writeAuditLog(
                $loanId,
                $userId,
                'BRANCH_CREDIT_OFFICER',
                'SUBMIT',
                'DRAFT',
                'PENDING:' . self::STAGE_ORDER[1],
                $comments
            );

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // Notification failures must never look like the submission itself
        // failed - the transaction above already committed successfully.
        try {
            $this->notifier->notifyRoleQueue(self::STAGE_ORDER[1], $data['branch_name'], $loanId, $reference);
        } catch (Throwable $e) {
            error_log('Loan submission notification failed (submission itself succeeded): ' . $e->getMessage());
        }

        return $this->getLoanById($loanId);
    }

    /**
     * Approve the loan at its current stage. Advances it to the next
     * stage in the pipeline, applying the CEO -> Board conditional gate.
     */
    public function approve(int $loanId, int $userId, string $actingRole, string $comments): array
    {
        return $this->transitionForward($loanId, $userId, $actingRole, $comments, 'APPROVE');
    }

    /**
     * Return the loan exactly one step backward to the previous reviewer.
     */
    public function returnLoan(int $loanId, int $userId, string $actingRole, string $comments): array
    {
        $this->validateComments($comments, true);

        $this->db->beginTransaction();
        try {
            $loan = $this->getLoanForUpdate($loanId);
            $this->assertPending($loan);
            $this->assertActingRoleMatchesQueue($loan, $actingRole);

            $currentIndex = $this->stageIndex($loan['current_stage_role']);
            if ($currentIndex === 0) {
                throw new LoanWorkflowException(
                    'This loan is already at the originating officer and cannot be returned further.'
                );
            }

            $previousStage = self::STAGE_ORDER[$currentIndex - 1];
            $previousSnapshot = 'PENDING:' . $loan['current_stage_role'];
            $newSnapshot = 'PENDING:' . $previousStage;

            $stmt = $this->db->prepare(
                'UPDATE loans SET current_stage_role = :stage WHERE id = :id'
            );
            $stmt->execute(['stage' => $previousStage, 'id' => $loanId]);

            $this->writeAuditLog(
                $loanId, $userId, $actingRole, 'RETURN', $previousSnapshot, $newSnapshot, $comments
            );

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        try {
            if ($previousStage === self::STAGE_ORDER[0]) {
                // Back with the specific originating officer, not a whole role queue.
                $this->notifier->notifyUser(
                    (int) $loan['created_by'],
                    "Loan {$loan['loan_reference']} was returned to you",
                    "{$actingRole} returned this loan for correction: " . trim($comments),
                    $loanId
                );
            } else {
                $this->notifier->notifyRoleQueue($previousStage, $loan['branch_name'], $loanId, $loan['loan_reference']);
            }
        } catch (Throwable $e) {
            error_log('Return notification failed (return itself succeeded): ' . $e->getMessage());
        }

        return $this->getLoanById($loanId);
    }

    /**
     * Reject the loan outright. Terminal - no further transitions possible.
     */
    public function reject(int $loanId, int $userId, string $actingRole, string $comments): array
    {
        $this->validateComments($comments, true);

        $this->db->beginTransaction();
        try {
            $loan = $this->getLoanForUpdate($loanId);
            $this->assertPending($loan);
            $this->assertActingRoleMatchesQueue($loan, $actingRole);

            $previousSnapshot = 'PENDING:' . $loan['current_stage_role'];

            $stmt = $this->db->prepare(
                "UPDATE loans SET status = 'REJECTED' WHERE id = :id"
            );
            $stmt->execute(['id' => $loanId]);

            $this->writeAuditLog(
                $loanId, $userId, $actingRole, 'REJECT', $previousSnapshot, 'REJECTED', $comments
            );

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        try {
            $this->notifier->notifyUser(
                (int) $loan['created_by'],
                "Loan {$loan['loan_reference']} was rejected",
                "{$actingRole} rejected this loan: " . trim($comments),
                $loanId
            );
        } catch (Throwable $e) {
            error_log('Rejection notification failed (rejection itself succeeded): ' . $e->getMessage());
        }

        return $this->getLoanById($loanId);
    }

    /**
     * Resubmit a loan that was previously RETURNED to the Branch Credit
     * Officer's queue, pushing it forward to the Branch Manager again.
     */
    public function resubmit(int $loanId, int $userId, string $comments): array
    {
        $this->validateComments($comments, true);

        $this->db->beginTransaction();
        try {
            $loan = $this->getLoanForUpdate($loanId);
            $this->assertPending($loan);

            if ($loan['current_stage_role'] !== self::STAGE_ORDER[0]) {
                throw new LoanWorkflowException('This loan is not awaiting resubmission.');
            }

            $nextStage = self::STAGE_ORDER[1];
            $previousSnapshot = 'PENDING:' . self::STAGE_ORDER[0];
            $newSnapshot = 'PENDING:' . $nextStage;

            $stmt = $this->db->prepare('UPDATE loans SET current_stage_role = :stage WHERE id = :id');
            $stmt->execute(['stage' => $nextStage, 'id' => $loanId]);

            $this->writeAuditLog(
                $loanId, $userId, 'BRANCH_CREDIT_OFFICER', 'SUBMIT', $previousSnapshot, $newSnapshot, $comments
            );

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        try {
            $this->notifier->notifyRoleQueue($nextStage, $loan['branch_name'], $loanId, $loan['loan_reference']);
        } catch (Throwable $e) {
            error_log('Resubmit notification failed (resubmit itself succeeded): ' . $e->getMessage());
        }

        return $this->getLoanById($loanId);
    }

    // =====================================================================
    // FORWARD TRANSITION (shared by approve())
    // =====================================================================

    private function transitionForward(
        int $loanId,
        int $userId,
        string $actingRole,
        string $comments,
        string $actionLabel
    ): array {
        $this->validateComments($comments, true);

        $this->db->beginTransaction();
        try {
            $loan = $this->getLoanForUpdate($loanId);
            $this->assertPending($loan);
            $this->assertActingRoleMatchesQueue($loan, $actingRole);

            $currentRole = $loan['current_stage_role'];
            $principal = (float) $loan['principal_amount'];
            $previousSnapshot = 'PENDING:' . $currentRole;

            if ($currentRole === 'CEO') {
                if ($principal > self::BOARD_THRESHOLD) {
                    // Route to the Board rather than finalize.
                    $stmt = $this->db->prepare(
                        "UPDATE loans SET current_stage_role = 'BOARD_OF_DIRECTORS' WHERE id = :id"
                    );
                    $stmt->execute(['id' => $loanId]);
                    $newSnapshot = 'PENDING:BOARD_OF_DIRECTORS';
                } else {
                    $stmt = $this->db->prepare(
                        "UPDATE loans SET status = 'APPROVED' WHERE id = :id"
                    );
                    $stmt->execute(['id' => $loanId]);
                    $newSnapshot = 'APPROVED';
                }
            } elseif ($currentRole === 'BOARD_OF_DIRECTORS') {
                $stmt = $this->db->prepare(
                    "UPDATE loans SET status = 'APPROVED' WHERE id = :id"
                );
                $stmt->execute(['id' => $loanId]);
                $newSnapshot = 'APPROVED';
            } else {
                $nextRole = self::STAGE_ORDER[$this->stageIndex($currentRole) + 1];
                $stmt = $this->db->prepare(
                    'UPDATE loans SET current_stage_role = :stage WHERE id = :id'
                );
                $stmt->execute(['stage' => $nextRole, 'id' => $loanId]);
                $newSnapshot = 'PENDING:' . $nextRole;
            }

            $this->writeAuditLog(
                $loanId, $userId, $actingRole, $actionLabel, $previousSnapshot, $newSnapshot, $comments
            );

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        try {
            if ($newSnapshot === 'APPROVED') {
                $this->notifier->notifyUser(
                    (int) $loan['created_by'],
                    "Loan {$loan['loan_reference']} was approved",
                    "Great news — loan {$loan['loan_reference']} has received final approval.",
                    $loanId
                );
            } else {
                // newSnapshot is "PENDING:<ROLE>" - pull the role back out.
                $nextRoleForNotify = substr($newSnapshot, strlen('PENDING:'));
                $this->notifier->notifyRoleQueue($nextRoleForNotify, $loan['branch_name'], $loanId, $loan['loan_reference']);
            }
        } catch (Throwable $e) {
            error_log('Approval notification failed (approval itself succeeded): ' . $e->getMessage());
        }

        return $this->getLoanById($loanId);
    }

    // =====================================================================
    // HELPERS
    // =====================================================================

    private function stageIndex(string $role): int
    {
        $idx = array_search($role, self::STAGE_ORDER, true);
        if ($idx === false) {
            throw new LoanWorkflowException("Unknown workflow stage role: {$role}");
        }
        return $idx;
    }

    private function assertPending(array $loan): void
    {
        if ($loan['status'] !== 'PENDING') {
            throw new LoanWorkflowException(
                "This loan is already {$loan['status']} and cannot be actioned further."
            );
        }
    }

    /**
     * Segregation-of-duties guard: the acting user's role must exactly
     * match the loan's current queue, and the SYSTEM_ADMIN role can never
     * action loans directly (view-only), preserving non-repudiation.
     */
    private function assertActingRoleMatchesQueue(array $loan, string $actingRole): void
    {
        if ($actingRole === 'SYSTEM_ADMIN') {
            throw new LoanWorkflowException('Administrators may not action loan approvals.');
        }
        if ($loan['current_stage_role'] !== $actingRole) {
            throw new LoanWorkflowException(
                'This loan is not currently in your review queue.'
            );
        }
    }

    private function validatePrincipal(float $amount): void
    {
        if ($amount <= 0) {
            throw new LoanWorkflowException('Principal amount must be greater than zero.');
        }
    }

    private function validateInterestRate(float $rate): void
    {
        if ($rate < 0) {
            throw new LoanWorkflowException('Interest rate cannot be negative.');
        }
        if ($rate > 100) {
            throw new LoanWorkflowException('Interest rate looks implausibly high (over 100% p.a.) - check the entry.');
        }
    }

    private function validateDurationMonths(int $months): void
    {
        if ($months < 1) {
            throw new LoanWorkflowException('Loan duration must be at least 1 month.');
        }
        if ($months > 360) {
            throw new LoanWorkflowException('Loan duration cannot exceed 360 months.');
        }
    }

    private function validateComments(string $comments, bool $required = false): void
    {
        $trimmed = trim($comments);
        if ($required && $trimmed === '') {
            throw new LoanWorkflowException('Auditor comments/justification are mandatory for this action.');
        }
        if (mb_strlen($trimmed) > 2000) {
            throw new LoanWorkflowException('Comments must be under 2000 characters.');
        }
    }

    private function writeAuditLog(
        int $loanId,
        int $userId,
        string $role,
        string $action,
        string $previousStatus,
        string $newStatus,
        string $comments
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO loan_audit_logs
                (loan_id, action_by_user_id, action_by_role, action_taken,
                 previous_status, new_status, comments)
             VALUES (:loan_id, :user_id, :role, :action, :prev, :new, :comments)'
        );
        $stmt->execute([
            'loan_id'  => $loanId,
            'user_id'  => $userId,
            'role'     => $role,
            'action'   => $action,
            'prev'     => $previousStatus,
            'new'      => $newStatus,
            'comments' => trim($comments),
        ]);
    }

    /**
     * Row-locking read used inside every mutating transaction to prevent
     * two reviewers from actioning the same loan concurrently.
     */
    private function getLoanForUpdate(int $loanId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM loans WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $loanId]);
        $loan = $stmt->fetch();
        if (!$loan) {
            throw new LoanWorkflowException('Loan not found.');
        }
        return $loan;
    }

    public function getLoanById(int $loanId): array
    {
        $stmt = $this->db->prepare(
            'SELECT l.*, c.full_name AS customer_name, c.ghana_card_pin, c.phone_number
             FROM loans l
             JOIN customers c ON c.id = l.customer_id
             WHERE l.id = :id'
        );
        $stmt->execute(['id' => $loanId]);
        $loan = $stmt->fetch();
        if (!$loan) {
            throw new LoanWorkflowException('Loan not found.');
        }
        return $loan;
    }

    public function getAuditTrail(int $loanId): array
    {
        $stmt = $this->db->prepare(
            'SELECT al.*, u.full_name AS actor_name
             FROM loan_audit_logs al
             JOIN users u ON u.id = al.action_by_user_id
             WHERE al.loan_id = :loan_id
             ORDER BY al.action_timestamp ASC, al.id ASC'
        );
        $stmt->execute(['loan_id' => $loanId]);
        return $stmt->fetchAll();
    }

    /**
     * Loans currently pending in a given role's queue - i.e. the dashboard
     * feed for that reviewer. Paginated; returns both the page of rows and
     * the total count so the UI can render page controls.
     */
    public function getQueueForRole(string $role, ?string $branchName = null, int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $sql = 'FROM loans l
                JOIN customers c ON c.id = l.customer_id
                WHERE l.status = "PENDING" AND l.current_stage_role = :role';
        $params = ['role' => $role];

        // Branch-level reviewers only see their own branch's loans.
        if ($branchName !== null && in_array($role, ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER'], true)) {
            $sql .= ' AND l.branch_name = :branch';
            $params['branch'] = $branchName;
        }

        $countStmt = $this->db->prepare('SELECT COUNT(*) ' . $sql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->db->prepare(
            'SELECT l.*, c.full_name AS customer_name ' . $sql . " ORDER BY l.created_at ASC LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);

        return [
            'rows'        => $stmt->fetchAll(),
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => (int) ceil($total / $perPage) ?: 1,
        ];
    }

    /**
     * All loans matching optional filters, for reporting/CSV export -
     * intentionally unpaginated since exports need the full set, but
     * capped hard at 5,000 rows so a runaway filter can't exhaust memory.
     */
    public function getLoansForReport(array $filters = []): array
    {
        $sql = 'SELECT l.*, c.full_name AS customer_name, c.ghana_card_pin
                FROM loans l JOIN customers c ON c.id = l.customer_id WHERE 1=1';
        $params = [];

        if (!empty($filters['status'])) {
            $sql .= ' AND l.status = :status';
            $params['status'] = $filters['status'];
        }
        if (!empty($filters['branch_name'])) {
            $sql .= ' AND l.branch_name = :branch';
            $params['branch'] = $filters['branch_name'];
        }

        $sql .= ' ORDER BY l.created_at DESC LIMIT 5000';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Documents attached to a loan (ID scans, valuation reports, etc.) */
    public function getLoanDocuments(int $loanId): array
    {
        $stmt = $this->db->prepare(
            "SELECT d.*, u.full_name AS uploaded_by_name
             FROM documents d JOIN users u ON u.id = d.uploaded_by
             WHERE d.owner_type = 'LOAN' AND d.owner_id = :loan_id
             ORDER BY d.uploaded_at DESC"
        );
        $stmt->execute(['loan_id' => $loanId]);
        return $stmt->fetchAll();
    }

    private function generateLoanReference(): string
    {
        $year = date('Y');
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS cnt FROM loans WHERE loan_reference LIKE :pattern"
        );
        $stmt->execute(['pattern' => "RCB-LN-{$year}-%"]);
        $count = (int) $stmt->fetch()['cnt'];
        $next = str_pad((string) ($count + 1), 4, '0', STR_PAD_LEFT);
        return "RCB-LN-{$year}-{$next}";
    }
}
