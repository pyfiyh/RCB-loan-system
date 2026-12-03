<?php
/**
 * config/session.php
 * Session bootstrap + auth/CSRF helpers shared by every page and the API.
 */

declare(strict_types=1);

session_start();

// =============================================================================
// Auth
// =============================================================================

function currentUser(): ?array
{
    return $_SESSION['user'] ?? null;
}

function requireLogin(): array
{
    $user = currentUser();
    if (!$user) {
        http_response_code(401);
        header('Content-Type: application/json');
        die(json_encode(['success' => false, 'message' => 'Not authenticated. Please log in.']));
    }
    return $user;
}

function requireRole(array $allowedRoles): array
{
    $user = requireLogin();
    if (!in_array($user['role'], $allowedRoles, true)) {
        http_response_code(403);
        header('Content-Type: application/json');
        die(json_encode(['success' => false, 'message' => 'You are not authorized to perform this action.']));
    }
    return $user;
}

// =============================================================================
// Pending two-factor login state
// A user id is stashed here between "password OK" and "OTP confirmed" -
// nothing in $_SESSION['user'] is set (i.e. not logged in) until the OTP
// step passes in verify_otp.php.
// =============================================================================

function setPendingOtpUser(int $userId): void
{
    $_SESSION['pending_otp_user_id'] = $userId;
    $_SESSION['pending_otp_started_at'] = time();
}

function getPendingOtpUserId(): ?int
{
    // Give the pending state a 10-minute window so a stale tab can't be
    // used to bypass the password step later.
    if (!isset($_SESSION['pending_otp_user_id'], $_SESSION['pending_otp_started_at'])) {
        return null;
    }
    if (time() - $_SESSION['pending_otp_started_at'] > 600) {
        clearPendingOtpUser();
        return null;
    }
    return (int) $_SESSION['pending_otp_user_id'];
}

function clearPendingOtpUser(): void
{
    unset($_SESSION['pending_otp_user_id'], $_SESSION['pending_otp_started_at']);
}

// =============================================================================
// CSRF
// One token per session, constant-time compared, required on every
// state-changing POST (forms and the AJAX API alike).
// =============================================================================

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Renders a hidden input for classic <form> POSTs. */
function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken()) . '">';
}

function verifyCsrf(?string $token): bool
{
    return is_string($token) && !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

/** Call at the top of any POST handler that isn't safe to CSRF-skip. */
function requireCsrf(?string $token): void
{
    if (!verifyCsrf($token)) {
        http_response_code(419);
        header('Content-Type: application/json');
        die(json_encode(['success' => false, 'message' => 'Your session has expired. Please refresh the page and try again.']));
    }
}
