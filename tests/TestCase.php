<?php
/**
 * tests/TestCase.php
 * Deliberately not PHPUnit - this environment has no package-manager
 * access, and the point of these tests is that they run on the same
 * bare PHP install the app itself runs on (`php tests/run_all_tests.php`,
 * nothing else required).
 */

declare(strict_types=1);

class TestCase
{
    private int $passed = 0;
    private int $failed = 0;
    private array $failures = [];

    public function run(string $name, callable $fn): void
    {
        try {
            $fn($this);
            $this->passed++;
            echo "  [PASS] {$name}\n";
        } catch (Throwable $e) {
            $this->failed++;
            $this->failures[] = "{$name}: {$e->getMessage()}";
            echo "  [FAIL] {$name} - {$e->getMessage()}\n";
        }
    }

    public function skip(string $name, string $reason): void
    {
        echo "  [SKIP] {$name} - {$reason}\n";
    }

    public function assertTrue(bool $condition, string $message = 'Expected true'): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    public function assertFalse(bool $condition, string $message = 'Expected false'): void
    {
        $this->assertTrue(!$condition, $message);
    }

    /** Loose comparison on purpose - "1100" vs 1100.0 vs 1100 should all pass for money assertions. */
    public function assertEquals($expected, $actual, string $message = ''): void
    {
        if ($expected != $actual) {
            throw new RuntimeException($message ?: 'Expected ' . var_export($expected, true) . ' got ' . var_export($actual, true));
        }
    }

    public function assertSame($expected, $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($message ?: 'Expected (strict) ' . var_export($expected, true) . ' got ' . var_export($actual, true));
        }
    }

    public function assertThrows(callable $fn, string $expectedExceptionClass, string $message = ''): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            if (!($e instanceof $expectedExceptionClass)) {
                throw new RuntimeException($message ?: "Expected {$expectedExceptionClass}, got " . get_class($e) . ': ' . $e->getMessage());
            }
            return;
        }
        throw new RuntimeException($message ?: "Expected {$expectedExceptionClass} to be thrown, but nothing was thrown");
    }

    public function summary(): array
    {
        return ['passed' => $this->passed, 'failed' => $this->failed, 'failures' => $this->failures];
    }
}
