<?php
/**
 * config/db.php
 *
 * Secure PDO database connection handler for the RCB Loan Tracking System.
 * Uses a singleton pattern so the whole request lifecycle shares one
 * connection, with prepared-statement emulation disabled so PDO uses
 * real server-side prepared statements (best SQL-injection protection).
 */

declare(strict_types=1);

class Database
{
    private static ?PDO $instance = null;

    // ---- Connection settings -------------------------------------------------
    // In production, move these into a .env file loaded outside the web root.
    private const DB_HOST    = '127.0.0.1';
    private const DB_PORT    = '3306';
    private const DB_NAME    = 'rcb_loan_db';
    private const DB_USER    = 'root';
    private const DB_PASS    = '';       // Set your XAMPP MySQL root password here
    private const DB_CHARSET = 'utf8mb4';

    private function __construct()
    {
        // Prevent instantiation - use Database::getConnection()
    }

    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                self::DB_HOST,
                self::DB_PORT,
                self::DB_NAME,
                self::DB_CHARSET
            );

            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false, // real prepared statements
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ];

            try {
                self::$instance = new PDO($dsn, self::DB_USER, self::DB_PASS, $options);
            } catch (PDOException $e) {
                // Never leak connection credentials/details to the client.
                error_log('DB Connection Error: ' . $e->getMessage());

                // Under CLI (the test runner is the only caller that ever runs
                // this way), die() would prevent tests/run_all_tests.php from
                // catching the failure and reporting "database unavailable,
                // skipping" cleanly - so re-throw instead. Every real web
                // request still gets the exact same die()-with-JSON behavior
                // as before; this only changes CLI, which the app itself
                // never runs under.
                if (PHP_SAPI === 'cli') {
                    throw $e;
                }

                http_response_code(500);
                die(json_encode([
                    'success' => false,
                    'message' => 'A database connection error occurred. Please contact the system administrator.',
                ]));
            }
        }

        return self::$instance;
    }

    // Disallow clone/unserialize of the singleton
    private function __clone() {}
    public function __wakeup()
    {
        throw new Exception('Cannot unserialize a singleton.');
    }
}
