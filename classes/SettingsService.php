<?php
/**
 * classes/SettingsService.php
 * Thin wrapper around the system_settings key/value table. Falls back to
 * hard-coded defaults if a key hasn't been set yet (fresh installs
 * running an old migration, or a key added after go-live).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

class SettingsService
{
    private const DEFAULTS = [
        'grace_period_days'            => '7',
        'overdue_penalty_rate_percent' => '2.00',
    ];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    public function getAll(): array
    {
        $stmt = $this->db->query('SELECT setting_key, setting_value FROM system_settings');
        $stored = [];
        foreach ($stmt->fetchAll() as $row) {
            $stored[$row['setting_key']] = $row['setting_value'];
        }
        return array_merge(self::DEFAULTS, $stored);
    }

    public function get(string $key): string
    {
        $stmt = $this->db->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();
        return $value !== false ? $value : (self::DEFAULTS[$key] ?? '');
    }

    public function getFloat(string $key): float
    {
        return (float) $this->get($key);
    }

    public function getInt(string $key): int
    {
        return (int) $this->get($key);
    }

    public function set(string $key, string $value, int $updatedBy): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO system_settings (setting_key, setting_value, updated_by)
             VALUES (:key, :value, :updated_by)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
        );
        $stmt->execute(['key' => $key, 'value' => $value, 'updated_by' => $updatedBy]);
    }
}
