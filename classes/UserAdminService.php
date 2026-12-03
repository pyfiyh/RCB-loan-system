<?php
/**
 * classes/UserAdminService.php
 * Staff account management, restricted to SYSTEM_ADMIN in the API layer.
 * Deliberately has no delete() - staff rows are referenced by loans.created_by
 * and loan_audit_logs.action_by_user_id (non-repudiation), so accounts are
 * deactivated, never removed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

class UserAdminException extends Exception {}

class UserAdminService
{
    public const ROLES = [
        'BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER', 'HO_CREDIT_OFFICER',
        'RISK_COMPLIANCE', 'CEO', 'BOARD_OF_DIRECTORS', 'SYSTEM_ADMIN',
    ];

    private const BRANCH_ROLES = ['BRANCH_CREDIT_OFFICER', 'BRANCH_MANAGER'];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    public function listUsers(): array
    {
        $stmt = $this->db->query(
            'SELECT id, staff_id, username, full_name, email, phone_number, role, branch_name,
                    is_active, failed_login_attempts, locked_until, created_at
             FROM users ORDER BY role, full_name'
        );
        return $stmt->fetchAll();
    }

    public function getUser(int $id): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, staff_id, username, full_name, email, phone_number, role, branch_name,
                    is_active, failed_login_attempts, locked_until, created_at
             FROM users WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        $user = $stmt->fetch();
        if (!$user) {
            throw new UserAdminException('User not found.');
        }
        return $user;
    }

    public function createUser(array $data, string $password): array
    {
        $this->validateRole($data['role']);
        $this->validatePassword($password);
        $branchName = $this->resolveBranchName($data['role'], $data['branch_name'] ?? null);

        foreach (['staff_id', 'username', 'email', 'full_name'] as $field) {
            if (empty(trim((string) ($data[$field] ?? '')))) {
                throw new UserAdminException("Field '{$field}' is required.");
            }
        }

        $dupe = $this->db->prepare(
            'SELECT id FROM users WHERE staff_id = :sid OR username = :uname OR email = :email'
        );
        $dupe->execute([
            'sid'   => $data['staff_id'],
            'uname' => $data['username'],
            'email' => $data['email'],
        ]);
        if ($dupe->fetch()) {
            throw new UserAdminException('A user with this staff ID, username, or email already exists.');
        }

        $stmt = $this->db->prepare(
            'INSERT INTO users (staff_id, username, password_hash, full_name, email, phone_number, role, branch_name, is_active)
             VALUES (:staff_id, :username, :hash, :full_name, :email, :phone, :role, :branch, 1)'
        );
        $stmt->execute([
            'staff_id'  => trim($data['staff_id']),
            'username'  => trim($data['username']),
            'hash'      => password_hash($password, PASSWORD_DEFAULT),
            'full_name' => trim($data['full_name']),
            'email'     => trim($data['email']),
            'phone'     => trim($data['phone_number'] ?? '') ?: null,
            'role'      => $data['role'],
            'branch'    => $branchName,
        ]);

        return $this->getUser((int) $this->db->lastInsertId());
    }

    /** Updates identity/role fields only - never touches password_hash. */
    public function updateUser(int $id, array $data, int $actingUserId): array
    {
        $this->validateRole($data['role']);
        $branchName = $this->resolveBranchName($data['role'], $data['branch_name'] ?? null);

        if ($id === $actingUserId && $data['role'] !== 'SYSTEM_ADMIN') {
            throw new UserAdminException('You cannot remove your own administrator role.');
        }

        foreach (['full_name', 'email'] as $field) {
            if (empty(trim((string) ($data[$field] ?? '')))) {
                throw new UserAdminException("Field '{$field}' is required.");
            }
        }

        $dupe = $this->db->prepare('SELECT id FROM users WHERE email = :email AND id != :id');
        $dupe->execute(['email' => $data['email'], 'id' => $id]);
        if ($dupe->fetch()) {
            throw new UserAdminException('Another user already has this email address.');
        }

        $stmt = $this->db->prepare(
            'UPDATE users SET full_name = :full_name, email = :email, phone_number = :phone,
                               role = :role, branch_name = :branch
             WHERE id = :id'
        );
        $stmt->execute([
            'full_name' => trim($data['full_name']),
            'email'     => trim($data['email']),
            'phone'     => trim($data['phone_number'] ?? '') ?: null,
            'role'      => $data['role'],
            'branch'    => $branchName,
            'id'        => $id,
        ]);

        return $this->getUser($id);
    }

    public function setActive(int $id, bool $active, int $actingUserId): array
    {
        if ($id === $actingUserId && !$active) {
            throw new UserAdminException('You cannot deactivate your own account.');
        }
        $stmt = $this->db->prepare('UPDATE users SET is_active = :active WHERE id = :id');
        $stmt->execute(['active' => $active ? 1 : 0, 'id' => $id]);
        return $this->getUser($id);
    }

    public function unlockAccount(int $id): array
    {
        $stmt = $this->db->prepare(
            'UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        return $this->getUser($id);
    }

    /** Admin-initiated password reset - sets a new password directly, no email round-trip. */
    public function resetPassword(int $id, string $newPassword): void
    {
        $this->validatePassword($newPassword);
        $stmt = $this->db->prepare(
            'UPDATE users SET password_hash = :hash, failed_login_attempts = 0, locked_until = NULL WHERE id = :id'
        );
        $stmt->execute(['hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $id]);
    }

    // =========================================================================
    private function validateRole(?string $role): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw new UserAdminException('Invalid role.');
        }
    }

    private function validatePassword(string $password): void
    {
        if (strlen($password) < 10) {
            throw new UserAdminException('Password must be at least 10 characters long.');
        }
    }

    private function resolveBranchName(string $role, ?string $branchName): ?string
    {
        $branchName = trim((string) $branchName);
        if (in_array($role, self::BRANCH_ROLES, true)) {
            if ($branchName === '') {
                throw new UserAdminException('Branch name is required for branch-level roles.');
            }
            return $branchName;
        }
        // Head-office roles: default to "Head Office" unless the admin overrides it.
        return $branchName !== '' ? $branchName : 'Head Office';
    }
}
