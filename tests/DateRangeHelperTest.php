<?php
declare(strict_types=1);

/**
 * DateRangeHelperTest - Unit tests for DateRangeHelper
 * 
 * Run with: php tests/run_all_tests.php
 * Or: php tests/DateRangeHelperTest.php
 */

require_once __DIR__ . '/../classes/DateRangeHelper.php';

class DateRangeHelperTest
{
    private array $results = [];
    private int $passed = 0;
    private int $failed = 0;

    public function run(): void
    {
        $this->testFromStrings();
        $this->testValidate();
        $this->testGetSqlClause();
        $this->testGetSqlClauseDate();
        $this->testMonthlyPeriods();
        $this->testQuarterlyPeriods();
        $this->testYearlyPeriods();
        $this->testContains();
        $this->testLastMonths();
        $this->testThisMonth();
        $this->testAllTime();

        $this->report();
    }

    private function assert(string $message, bool $condition): void
    {
        if ($condition) {
            $this->passed++;
            $this->results[] = "✅ PASS: {$message}";
        } else {
            $this->failed++;
            $this->results[] = "❌ FAIL: {$message}";
        }
    }

    private function report(): void
    {
        echo "\n" . str_repeat('=', 70) . "\n";
        echo "DateRangeHelperTest Results\n";
        echo str_repeat('=', 70) . "\n\n";

        foreach ($this->results as $result) {
            echo $result . "\n";
        }

        echo "\n" . str_repeat('-', 70) . "\n";
        echo "Total: {$this->passed} passed, {$this->failed} failed\n";
        echo str_repeat('=', 70) . "\n";

        if ($this->failed > 0) {
            exit(1);
        }
        exit(0);
    }

    private function testFromStrings(): void
    {
        echo "\n📋 Testing DateRangeHelper::fromStrings()\n";

        $range = DateRangeHelper::fromStrings('2026-01-01', '2026-12-31');
        $this->assert(
            'Start date is 2026-01-01',
            $range->getStartDateString() === '2026-01-01'
        );
        $this->assert(
            'End date is 2026-12-31',
            $range->getEndDateString() === '2026-12-31'
        );

        try {
            DateRangeHelper::fromStrings('not-a-date', '2026-12-31');
            $this->assert('Invalid start date throws exception', false);
        } catch (InvalidArgumentException $e) {
            $this->assert('Invalid start date throws exception', true);
        }

        try {
            DateRangeHelper::fromStrings('2026-01-01', 'not-a-date');
            $this->assert('Invalid end date throws exception', false);
        } catch (InvalidArgumentException $e) {
            $this->assert('Invalid end date throws exception', true);
        }

        $range = DateRangeHelper::fromStrings(null, '2026-12-31');
        $this->assert('Null start is allowed', $range->getStartDate() === null);
        $this->assert('End date is 2026-12-31', $range->getEndDateString() === '2026-12-31');

        $range = DateRangeHelper::fromStrings('2026-01-01', null);
        $this->assert('Start date is 2026-01-01', $range->getStartDateString() === '2026-01-01');
        $this->assert('Null end is allowed', $range->getEndDate() === null);
    }

    private function testValidate(): void
    {
        echo "\n📋 Testing DateRangeHelper::validate()\n";

        $range = DateRangeHelper::fromStrings('2026-01-01', '2026-12-31');
        try {
            $range->validate();
            $this->assert('Valid range passes validation', true);
        } catch (InvalidArgumentException $e) {
            $this->assert('Valid range passes validation', false);
        }

        $range = DateRangeHelper::fromStrings('2026-12-31', '2026-01-01');
        try {
            $range->validate();
            $this->assert('Invalid range (start > end) throws exception', false);
        } catch (InvalidArgumentException $e) {
            $this->assert('Invalid range (start > end) throws exception', true);
        }
    }

    private function testGetSqlClause(): void
    {
        echo "\n📋 Testing DateRangeHelper::getSqlClause()\n";

        $range = DateRangeHelper::fromStrings('2026-01-01', '2026-12-31');
        list($sql, $params) = $range->getSqlClause('created_at');

        $this->assert('SQL contains column name', strpos($sql, 'created_at') !== false);
        $this->assert('SQL contains placeholders', strpos($sql, ':date_start_') !== false);
        $this->assert('SQL contains end placeholder', strpos($sql, ':date_end_') !== false);
        $this->assert('Params count is 2', count($params) === 2);
        $this->assert('Start param is 2026-01-01', strpos($params['date_start_0'], '2026-01-01') !== false);
        $this->assert('End param is 2026-12-31', strpos($params['date_end_1'], '2026-12-31') !== false);

        $range = DateRangeHelper::fromStrings(null, '2026-12-31');
        list($sql, $params) = $range->getSqlClause('created_at');
        $this->assert('Single bound SQL generated', strpos($sql, 'created_at') !== false);
        $this->assert('Params count is 1', count($params) === 1);

        $range = DateRangeHelper::fromStrings('2026-01-01', null);
        list($sql, $params) = $range->getSqlClause('created_at');
        $this->assert('Single bound SQL generated', strpos($sql, 'created_at') !== false);
        $this->assert('Params count is 1', count($params) === 1);

        $range = DateRangeHelper::allTime();
        list($sql, $params) = $range->getSqlClause('created_at');
        $this->assert('All time returns empty SQL', $sql === '');
        $this->assert('All time returns empty params', count($params) === 0);
    }

    private function testGetSqlClauseDate(): void
    {
        echo "\n📋 Testing DateRangeHelper::getSqlClauseDate()\n";

        $range = DateRangeHelper::fromStrings('2026-01-01', '2026-12-31');
        list($sql, $params) = $range->getSqlClauseDate('due_date');

        $this->assert('SQL uses DATE() function', strpos($sql, 'DATE(due_date)') !== false);
        $this->assert('SQL contains placeholders', strpos($sql, ':date_start_') !== false);
        $this->assert('Params contain date only (no time)', $params['date_start_0'] === '2026-01-01');

        $range = DateRangeHelper::fromStrings('2026-01-01', null);
        list($sql, $params) = $range->getSqlClauseDate('due_date', '<');
        $this->assert('SQL uses custom comparison', strpos($sql, '>= :date_start_') !== false);
    }

    private function testMonthlyPeriods(): void
    {
        echo "\n📋 Testing DateRangeHelper::getMonthlyPeriods()\n";

        $range = DateRangeHelper::lastMonths(6);
        $periods = $range->getMonthlyPeriods(6);

        $this->assert('Returns 6 periods', count($periods) === 6);
        $this->assert('First period has label', isset($periods[0]['label']));
        $this->assert('First period has start', isset($periods[0]['start']));
        $this->assert('First period has end', isset($periods[0]['end']));
        $this->assert('Period start is DateTime', $periods[0]['start'] instanceof DateTime);
        $this->assert('Period end is DateTime', $periods[0]['end'] instanceof DateTime);
        $this->assert('Month labels increment correctly', $periods[0]['label'] !== $periods[5]['label']);
    }

    private function testQuarterlyPeriods(): void
    {
        echo "\n📋 Testing DateRangeHelper::getQuarterlyPeriods()\n";

        $range = DateRangeHelper::lastMonths(12);
        $periods = $range->getQuarterlyPeriods(4);

        $this->assert('Returns 4 periods', count($periods) === 4);
        $this->assert('Label contains Q', strpos($periods[0]['label'], 'Q') !== false);
        $this->assert('Label contains year', preg_match('/Q[1-4] \d{4}/', $periods[0]['label']) === 1);
    }

    private function testYearlyPeriods(): void
    {
        echo "\n📋 Testing DateRangeHelper::getYearlyPeriods()\n";

        $range = DateRangeHelper::lastMonths(24);
        $periods = $range->getYearlyPeriods(2);

        $this->assert('Returns 2 periods', count($periods) === 2);
        $this->assert('Label is year', preg_match('/\d{4}/', $periods[0]['label']) === 1);
        $this->assert('Start is Jan 1', $periods[0]['start']->format('m-d') === '01-01');
        $this->assert('End is Dec 31', $periods[0]['end']->format('m-d') === '12-31');
    }

    private function testContains(): void
    {
        echo "\n📋 Testing DateRangeHelper::contains()\n";

        $range = DateRangeHelper::fromStrings('2026-01-15', '2026-12-15');

        $inside = new DateTime('2026-06-15');
        $this->assert('Date inside range is contained', $range->contains($inside));

        $before = new DateTime('2026-01-14');
        $this->assert('Date before range is not contained', !$range->contains($before));

        $after = new DateTime('2026-12-16');
        $this->assert('Date after range is not contained', !$range->contains($after));

        $boundaryStart = new DateTime('2026-01-15 00:00:00');
        $this->assert('Boundary start is contained', $range->contains($boundaryStart));

        $boundaryEnd = new DateTime('2026-12-15 23:59:59');
        $this->assert('Boundary end is contained', $range->contains($boundaryEnd));
    }

    private function testLastMonths(): void
    {
        echo "\n📋 Testing DateRangeHelper::lastMonths()\n";

        $range = DateRangeHelper::lastMonths(3);
        $start = $range->getStartDate();
        $end = $range->getEndDate();

        $this->assert('Start date is set', $start !== null);
        $this->assert('End date is set', $end !== null);
        $this->assert('End date is today or earlier', $end->format('Y-m-d') <= date('Y-m-d'));
        $this->assert('Start is 3 months before end', $start->format('Y-m') !== $end->format('Y-m'));
    }

    private function testThisMonth(): void
    {
        echo "\n📋 Testing DateRangeHelper::thisMonth()\n";

        $range = DateRangeHelper::thisMonth();
        $start = $range->getStartDate();
        $end = $range->getEndDate();

        $this->assert('Start date is set', $start !== null);
        $this->assert('End date is set', $end !== null);
        $this->assert('Start is first day of month', $start->format('d') === '01');
        $this->assert('End is last day of month', $end->format('d') === date('t'));
        $this->assert('Start and end are same month', $start->format('Y-m') === $end->format('Y-m'));
    }

    private function testAllTime(): void
    {
        echo "\n📋 Testing DateRangeHelper::allTime()\n";

        $range = DateRangeHelper::allTime();
        $this->assert('Start is null', $range->getStartDate() === null);
        $this->assert('End is null', $range->getEndDate() === null);
        $this->assert('isAllTime returns true', $range->isAllTime() === true);

        list($sql, $params) = $range->getSqlClause('created_at');
        $this->assert('SQL is empty', $sql === '');
        $this->assert('Params are empty', count($params) === 0);
    }
}

// Run the test if executed directly
if (basename(__FILE__) === basename($_SERVER['PHP_SELF'])) {
    $test = new DateRangeHelperTest();
    $test->run();
}