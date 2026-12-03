<?php
/**
 * api/process_admin.php
 * Staff account management API - every action requires SYSTEM_ADMIN.
 * Same conventions as api/process_loan.php: JSON responses, CSRF on POST.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../classes/UserAdminService.php';
require_once __DIR__ . '/../classes/SettingsService.php';

function respond(bool $success, string $message, array $data = [], int $httpCode = 200): void
{
    http_response_code($httpCode);
    echo json_encode(array_merge(
        ['success' => $success, 'message' => $message],
        $data ? ['data' => $data] : []
    ));
    exit;
}

$action = $_REQUEST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf($_POST['csrf_token'] ?? null);
}

$admin = requireRole(['SYSTEM_ADMIN']);
$service = new UserAdminService();
$settingsService = new SettingsService();

try {
    switch ($action) {

        case 'list_users': {
            respond(true, 'Users loaded.', ['users' => $service->listUsers()]);
        }

        case 'create_user': {
            if (empty($_POST['password'])) {
                respond(false, 'A password is required.', [], 422);
            }
            $user = $service->createUser($_POST, $_POST['password']);
            respond(true, "Account created for {$user['full_name']}.", ['user' => $user]);
        }

        case 'update_user': {
            $userId = (int) ($_POST['id'] ?? 0);
            if ($userId <= 0) {
                respond(false, 'A valid user id is required.', [], 422);
            }
            $user = $service->updateUser($userId, $_POST, (int) $admin['id']);
            respond(true, "Account updated for {$user['full_name']}.", ['user' => $user]);
        }

        case 'set_active': {
            $userId = (int) ($_POST['id'] ?? 0);
            $active = ($_POST['active'] ?? '') === '1';
            if ($userId <= 0) {
                respond(false, 'A valid user id is required.', [], 422);
            }
            $user = $service->setActive($userId, $active, (int) $admin['id']);
            respond(true, $active ? 'Account reactivated.' : 'Account deactivated.', ['user' => $user]);
        }

        case 'unlock_account': {
            $userId = (int) ($_POST['id'] ?? 0);
            if ($userId <= 0) {
                respond(false, 'A valid user id is required.', [], 422);
            }
            $user = $service->unlockAccount($userId);
            respond(true, 'Account unlocked.', ['user' => $user]);
        }

        case 'reset_password': {
            $userId = (int) ($_POST['id'] ?? 0);
            $newPassword = $_POST['password'] ?? '';
            if ($userId <= 0) {
                respond(false, 'A valid user id is required.', [], 422);
            }
            $service->resetPassword($userId, $newPassword);
            respond(true, 'Password reset. Share the new password with the staff member securely.');
        }

        case 'get_settings': {
            respond(true, 'Settings loaded.', ['settings' => $settingsService->getAll()]);
        }

        case 'update_settings': {
            $graceDays = (int) ($_POST['grace_period_days'] ?? -1);
            $penaltyRate = $_POST['overdue_penalty_rate_percent'] ?? null;

            if ($graceDays < 0 || $graceDays > 90) {
                respond(false, 'Grace period must be between 0 and 90 days.', [], 422);
            }
            if (!is_numeric($penaltyRate) || (float) $penaltyRate < 0 || (float) $penaltyRate > 100) {
                respond(false, 'Overdue penalty rate must be a number between 0 and 100.', [], 422);
            }

            $settingsService->set('grace_period_days', (string) $graceDays, (int) $admin['id']);
            $settingsService->set('overdue_penalty_rate_percent', number_format((float) $penaltyRate, 2, '.', ''), (int) $admin['id']);

            respond(true, 'Settings updated.', ['settings' => $settingsService->getAll()]);
        }

        default:
            respond(false, 'Unknown action.', [], 400);
    }
} catch (UserAdminException $e) {
    respond(false, $e->getMessage(), [], 422);
} catch (Throwable $e) {
    error_log('process_admin.php error: ' . $e->getMessage());
    respond(false, 'An unexpected server error occurred.', [], 500);
}
