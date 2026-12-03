<?php
declare(strict_types=1);

/**
 * DateRangeHelper - Centralized date range handling for reports and dashboards
 * 
 * Provides:
 * - Validation of date ranges
 * - SQL WHERE clause generation
 * - Period generation (monthly, quarterly, yearly)
 * - Consistent date formatting
 * 
 * All date inputs are validated, and SQL generation uses parameter placeholders
 * for PDO prepared statements.
 */
class DateRangeHelper
{
    private ?DateTime $startDate;
    private ?DateTime $endDate;
    private ?DateInterval $interval;

    /**
     * Create from string dates (YYYY-MM-DD format)
     * 
     * @param string|null $start Start date (YYYY-MM-DD)
     * @param string|null $end End date (YYYY-MM-DD)
     * @throws InvalidArgumentException If dates are invalid
     */
    public static function fromStrings(?string $start, ?string $end): self
    {
        $instance = new self();
        
        if ($start !== null && $start !== '') {
            $startDate = DateTime::createFromFormat('Y-m-d', $start);
            if ($startDate === false) {
                throw new InvalidArgumentException("Invalid start date format: {$start}. Expected YYYY-MM-DD.");
            }
            $instance->startDate = $startDate;
        }
        
        if ($end !== null && $end !== '') {
            $endDate = DateTime::createFromFormat('Y-m-d', $end);
            if ($endDate === false) {
                throw new InvalidArgumentException("Invalid end date format: {$end}. Expected YYYY-MM-DD.");
            }
            $instance->endDate = $endDate;
        }
        
        return $instance;
    }

    /**
     * Create from DateTime objects
     */
    public static function fromDates(DateTime $start, DateTime $end): self
    {
        $instance = new self();
        $instance->startDate = clone $start;
        $instance->endDate = clone $end;
        $instance->startDate->setTime(0, 0, 0);
        $instance->endDate->setTime(23, 59, 59);
        return $instance;
    }

    /**
     * Create a "last N months" range
     */
    public static function lastMonths(int $months): self
    {
        $end = new DateTime();
        $end->setTime(23, 59, 59);
        
        $start = clone $end;
        $start->modify("-{$months} months");
        $start->setTime(0, 0, 0);
        
        return self::fromDates($start, $end);
    }

    /**
     * Create a "this month" range
     */
    public static function thisMonth(): self
    {
        $start = new DateTime('first day of this month');
        $start->setTime(0, 0, 0);
        
        $end = new DateTime('last day of this month');
        $end->setTime(23, 59, 59);
        
        return self::fromDates($start, $end);
    }

    /**
     * Create an "all time" range (null start/end)
     */
    public static function allTime(): self
    {
        return new self();
    }

    /**
     * Validate that start <= end (if both are set)
     * 
     * @throws InvalidArgumentException If start > end
     */
    public function validate(): self
    {
        if ($this->startDate !== null && $this->endDate !== null) {
            if ($this->startDate > $this->endDate) {
                throw new InvalidArgumentException(
                    "Start date ({$this->startDate->format('Y-m-d')}) cannot be after end date ({$this->endDate->format('Y-m-d')})"
                );
            }
        }
        return $this;
    }

    /**
     * Get SQL WHERE clause for a date column
     * 
     * Returns an array with:
     * - 'sql': The SQL fragment
     * - 'params': The parameter values for PDO
     * 
     * @param string $column The column name (e.g., 'created_at', 'disbursed_at')
     * @param string $comparison Comparison operator for end date (e.g., '<=' vs '<')
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function getSqlClause(string $column, string $comparison = '<='): array
    {
        $parts = [];
        $params = [];
        $paramCounter = 0;

        if ($this->startDate !== null) {
            $key = "date_start_{$paramCounter}";
            $parts[] = "{$column} >= :{$key}";
            $params[$key] = $this->startDate->format('Y-m-d H:i:s');
            $paramCounter++;
        }

        if ($this->endDate !== null) {
            $key = "date_end_{$paramCounter}";
            $parts[] = "{$column} {$comparison} :{$key}";
            $params[$key] = $this->endDate->format('Y-m-d H:i:s');
            $paramCounter++;
        }

        if (empty($parts)) {
            return ['', []];
        }

        return ['(' . implode(' AND ', $parts) . ')', $params];
    }

    /**
     * Get SQL WHERE clause with date-only comparison (no time component)
     */
    public function getSqlClauseDate(string $column, string $comparison = '<='): array
    {
        $parts = [];
        $params = [];
        $paramCounter = 0;

        if ($this->startDate !== null) {
            $key = "date_start_{$paramCounter}";
            $parts[] = "DATE({$column}) >= :{$key}";
            $params[$key] = $this->startDate->format('Y-m-d');
            $paramCounter++;
        }

        if ($this->endDate !== null) {
            $key = "date_end_{$paramCounter}";
            $parts[] = "DATE({$column}) {$comparison} :{$key}";
            $params[$key] = $this->endDate->format('Y-m-d');
            $paramCounter++;
        }

        if (empty($parts)) {
            return ['', []];
        }

        return ['(' . implode(' AND ', $parts) . ')', $params];
    }

    /**
     * Generate monthly periods for trend analysis
     * 
     * @param int $months Number of months to generate
     * @return array<array{label: string, start: DateTime, end: DateTime}>
     */
    public function getMonthlyPeriods(int $months): array
    {
        $periods = [];
        $end = $this->endDate ?? new DateTime();
        $end->setTime(23, 59, 59);

        for ($i = $months - 1; $i >= 0; $i--) {
            $monthStart = clone $end;
            $monthStart->modify("-{$i} months");
            $monthStart->setTime(0, 0, 0);
            
            $monthEnd = clone $monthStart;
            $monthEnd->modify('last day of this month');
            $monthEnd->setTime(23, 59, 59);

            $periods[] = [
                'label' => $monthStart->format('M Y'),
                'start' => clone $monthStart,
                'end' => clone $monthEnd,
            ];
        }

        return $periods;
    }

    /**
     * Generate quarterly periods
     */
    public function getQuarterlyPeriods(int $quarters): array
    {
        $periods = [];
        $end = $this->endDate ?? new DateTime();
        $end->setTime(23, 59, 59);

        for ($i = $quarters - 1; $i >= 0; $i--) {
            $quarterStart = clone $end;
            $quarterStart->modify("-{$i} quarters");
            $quarterStart->modify('first day of this month');
            $quarterStart->setTime(0, 0, 0);
            
            $quarterEnd = clone $quarterStart;
            $quarterEnd->modify('last day of this month');
            $quarterEnd->modify('+2 months');
            $quarterEnd->modify('last day of this month');
            $quarterEnd->setTime(23, 59, 59);

            $periods[] = [
                'label' => 'Q' . ceil($quarterStart->format('n') / 3) . ' ' . $quarterStart->format('Y'),
                'start' => clone $quarterStart,
                'end' => clone $quarterEnd,
            ];
        }

        return $periods;
    }

    /**
     * Generate yearly periods
     */
    public function getYearlyPeriods(int $years): array
    {
        $periods = [];
        $end = $this->endDate ?? new DateTime();
        $end->setTime(23, 59, 59);

        for ($i = $years - 1; $i >= 0; $i--) {
            $yearStart = clone $end;
            $yearStart->modify("-{$i} years");
            $yearStart->modify('first day of January');
            $yearStart->setTime(0, 0, 0);
            
            $yearEnd = clone $yearStart;
            $yearEnd->modify('last day of December');
            $yearEnd->setTime(23, 59, 59);

            $periods[] = [
                'label' => $yearStart->format('Y'),
                'start' => clone $yearStart,
                'end' => clone $yearEnd,
            ];
        }

        return $periods;
    }

    /**
     * Get start date as DateTime
     */
    public function getStartDate(): ?DateTime
    {
        return $this->startDate ? clone $this->startDate : null;
    }

    /**
     * Get end date as DateTime
     */
    public function getEndDate(): ?DateTime
    {
        return $this->endDate ? clone $this->endDate : null;
    }

    /**
     * Get start date as string (YYYY-MM-DD)
     */
    public function getStartDateString(): ?string
    {
        return $this->startDate ? $this->startDate->format('Y-m-d') : null;
    }

    /**
     * Get end date as string (YYYY-MM-DD)
     */
    public function getEndDateString(): ?string
    {
        return $this->endDate ? $this->endDate->format('Y-m-d') : null;
    }

    /**
     * Check if a date is within the range
     */
    public function contains(DateTime $date): bool
    {
        if ($this->startDate !== null && $date < $this->startDate) {
            return false;
        }
        if ($this->endDate !== null && $date > $this->endDate) {
            return false;
        }
        return true;
    }

    /**
     * Get the interval between start and end dates
     */
    public function getInterval(): ?DateInterval
    {
        if ($this->startDate === null || $this->endDate === null) {
            return null;
        }
        return $this->startDate->diff($this->endDate);
    }

    /**
     * Get the number of days in the range
     */
    public function getDayCount(): ?int
    {
        $interval = $this->getInterval();
        if ($interval === null) {
            return null;
        }
        return (int) $interval->days + 1;
    }

    /**
     * Check if the range is all time (no start or end)
     */
    public function isAllTime(): bool
    {
        return $this->startDate === null && $this->endDate === null;
    }

    /**
     * Check if the range has a start date
     */
    public function hasStart(): bool
    {
        return $this->startDate !== null;
    }

    /**
     * Check if the range has an end date
     */
    public function hasEnd(): bool
    {
        return $this->endDate !== null;
    }

    /**
     * Convert to array for JSON serialization
     */
    public function toArray(): array
    {
        return [
            'start' => $this->getStartDateString(),
            'end' => $this->getEndDateString(),
            'is_all_time' => $this->isAllTime(),
        ];
    }

    private function __construct()
    {
        $this->startDate = null;
        $this->endDate = null;
    }
}