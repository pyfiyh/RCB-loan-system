<?php
/**
 * classes/NotificationService.php
 *
 * In this XAMPP build there is no live SMTP or SMS gateway configured, so
 * "sending" a notification means: write a row to the notifications table
 * (visible in notifications.php as an in-app inbox) and, when
 * DEV_MODE_SHOW_NOTIFICATIONS is on, hand the message back to the caller
 * so pages like login/forgot-password can display it directly instead of
 * requiring a real inbox during a demo.
 *
 * TO GO LIVE:
 *   - sendEmail(): wire up PHPMailer (composer require phpmailer/phpmailer)
 *     against your bank's SMTP relay.
 *   - sendSms(): wire up a Ghanaian SMS gateway such as Hubtel or mNotify's
 *     HTTP API using their REST credentials.
 * Both are marked below with a single TODO block - the rest of the app
 * (LoanWorkflow, login flow) already calls through this class, so no other
 * file needs to change when you swap these in.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

class NotificationService
{
    /** Shows OTPs / reset links inline on-screen since there's no real inbox in dev. */
    public const DEV_MODE_SHOW_NOTIFICATIONS = true;

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * Notify every active user currently holding a given role (optionally
     * scoped to a branch) that a loan has landed in their queue.
     */
    public function notifyRoleQueue(string $role, ?string $branchName, int $loanId, string $loanReference): void
    {
        $sql = 'SELECT id, email, phone_number FROM users WHERE role = :role AND is_active = 1';
        $params = ['role' => $role];
        if ($branchName !== null && in_array($role, ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER'], true)) {
            $sql .= ' AND branch_name = :branch';
            $params['branch'] = $branchName;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $subject = "Loan {$loanReference} awaiting your review";
        $message = "Loan {$loanReference} has been routed to your queue and requires action.";

        foreach ($stmt->fetchAll() as $user) {
            $this->send((int) $user['id'], 'IN_APP', $subject, $message, $loanId);
            $this->send((int) $user['id'], 'EMAIL', $subject, $message, $loanId, $user['email']);
        }
    }

    /** Notify a single user directly (e.g. the originating BCO on final decision or a return). */
    public function notifyUser(int $userId, string $subject, string $message, ?int $loanId = null): void
    {
        $this->send($userId, 'IN_APP', $subject, $message, $loanId);

        $stmt = $this->db->prepare('SELECT email FROM users WHERE id = :id');
        $stmt->execute(['id' => $userId]);
        $email = $stmt->fetchColumn();
        if ($email) {
            $this->send($userId, 'EMAIL', $subject, $message, $loanId, $email);
        }
    }

    /** Send (log) a one-off SMS, e.g. login OTP delivery. Returns the message for dev-mode display. */
    public function sendOtpSms(int $userId, string $phoneNumber, string $code): string
    {
        $message = "Your RCB Loan System login code is {$code}. It expires in 5 minutes. Do not share this code.";
        $this->send($userId, 'SMS', 'Your login verification code', $message, null, $phoneNumber);
        return $message;
    }

    /** Send (log) a password-reset link. Returns the message for dev-mode display. */
    public function sendPasswordResetEmail(int $userId, string $email, string $resetLink): string
    {
        $message = "We received a request to reset your RCB Loan System password. "
            . "Use this link within 30 minutes: {$resetLink}";
        $this->send($userId, 'EMAIL', 'Reset your password', $message, null, $email);
        return $message;
    }

    // =========================================================================
    private function send(
        int $userId,
        string $channel,
        string $subject,
        string $message,
        ?int $loanId = null,
        ?string $destination = null
    ): void {
        // ---- TODO (go-live): replace this log-only block -----------------
        // if ($channel === 'EMAIL') { $this->realSendEmail($destination, $subject, $message); }
        // if ($channel === 'SMS')   { $this->realSendSms($destination, $message); }
        // --------------------------------------------------------------------

        $stmt = $this->db->prepare(
            'INSERT INTO notifications (user_id, loan_id, channel, subject, message, status)
             VALUES (:user_id, :loan_id, :channel, :subject, :message, \'SENT\')'
        );
        $stmt->execute([
            'user_id' => $userId,
            'loan_id' => $loanId,
            'channel' => $channel,
            'subject' => $subject,
            'message' => $message,
        ]);
    }
}
