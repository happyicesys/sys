<?php

namespace App\Services\Reconciliation;

use Carbon\CarbonImmutable;

/**
 * A GST quarter (Brian with the admin, 2026-12-05): calendar quarters Jan–Mar, Apr–Jun, Jul–Sep,
 * Oct–Dec, each filed by the last day of the month after it (Jan–Mar by 30 Apr).
 */
final class GstQuarter
{
    private function __construct(public readonly int $year, public readonly int $quarter) {}

    public static function of(int $year, int $quarter): self
    {
        return new self($year, max(1, min(4, $quarter)));
    }

    /** "2026Q4" → that quarter; anything else → the last quarter that has ended. */
    public static function parse(?string $key, ?CarbonImmutable $today = null): self
    {
        if ($key !== null && preg_match('/^(20\d{2})Q([1-4])$/', $key, $m)) {
            return self::of((int) $m[1], (int) $m[2]);
        }

        return self::lastEnded($today);
    }

    public static function containing(CarbonImmutable $day): self
    {
        return self::of($day->year, intdiv($day->month - 1, 3) + 1);
    }

    public static function lastEnded(?CarbonImmutable $today = null): self
    {
        $today ??= CarbonImmutable::today();

        return self::containing($today)->previous();
    }

    public function previous(): self
    {
        return $this->quarter === 1 ? self::of($this->year - 1, 4) : self::of($this->year, $this->quarter - 1);
    }

    public function key(): string
    {
        return $this->year.'Q'.$this->quarter;
    }

    public function start(): CarbonImmutable
    {
        return CarbonImmutable::create($this->year, ($this->quarter - 1) * 3 + 1, 1)->startOfDay();
    }

    public function end(): CarbonImmutable
    {
        return $this->start()->addMonths(3)->subDay();
    }

    public function due(): CarbonImmutable
    {
        return $this->end()->addDay()->endOfMonth()->startOfDay();
    }

    /** @return CarbonImmutable[] the first day of each of its three months */
    public function months(): array
    {
        return [$this->start(), $this->start()->addMonth(), $this->start()->addMonths(2)];
    }

    /** "Jul – Sep 2026" pieces for the page: [first month, last month, year]. */
    public function label(): string
    {
        return $this->start()->format('M').' – '.$this->end()->format('M Y');
    }

    /** @return array<int, array{key: string, label: string}> the last $n quarters, newest first. */
    public static function options(int $n = 8, ?CarbonImmutable $today = null): array
    {
        $q = self::containing($today ?? CarbonImmutable::today());
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = ['key' => $q->key(), 'label' => $q->label()];
            $q = $q->previous();
        }

        return $out;
    }
}
