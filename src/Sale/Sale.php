<?php
declare(strict_types=1);

namespace ScriptFUSION\Steam250\SiteGenerator\Sale;

final readonly class Sale
{
    private const UPCOMING_SALE_WINDOW_SECONDS = 14 * 24 * 60 * 60;

    private function __construct(
        public string $name,
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public bool $active,
        public array $countdown,
    ) {
    }

    /**
     * Creates the view model for an active sale or a sale starting within the next 14 days.
     *
     * Returns null when there is no sale, the sale has ended, or it starts beyond the disclosure window. Countdown
     * values describe the time until the sale starts when upcoming, or until it ends when active.
     *
     * @param array{name: string, start: string, end: string}|null $row Sale database row.
     * @param \DateTimeImmutable|null $now Current time, injectable for deterministic boundary calculations.
     */
    public static function fromRow(?array $row, ?\DateTimeImmutable $now = null): ?self
    {
        if ($row === null) {
            return null;
        }

        $timezone = new \DateTimeZone('America/Los_Angeles');
        $start = new \DateTimeImmutable($row['start'])->setTimezone($timezone);
        $end = new \DateTimeImmutable($row['end'])->setTimezone($timezone);
        $now ??= new \DateTimeImmutable();
        $nowTimestamp = $now->getTimestamp();
        $startTimestamp = $start->getTimestamp();

        if ($startTimestamp <= $nowTimestamp && $nowTimestamp < $end->getTimestamp()) {
            $active = true;
        } elseif (
            $startTimestamp > $nowTimestamp
            && $startTimestamp <= $nowTimestamp + self::UPCOMING_SALE_WINDOW_SECONDS
        ) {
            $active = false;
        } else {
            return null;
        }

        $remainingMilliseconds = max(
            0,
            ($active ? $end : $start)->getTimestamp() * 1000 - (int)$now->format('Uv'),
        );
        $remaining = intdiv($remainingMilliseconds, 1000);
        $units = [
            'days' => intdiv($remaining, 24 * 60 * 60),
            'hours' => intdiv($remaining, 60 * 60) % 24,
            'minutes' => intdiv($remaining, 60) % 60,
            'seconds' => $remaining % 60,
            'milliseconds' => $remainingMilliseconds % 1000,
        ];
        $highlight = array_find_key($units, static fn (int $value): bool => $value > 0);
        $leadingZeros = array_slice(
            $units,
            0,
            $highlight === null ? count($units) : array_search($highlight, array_keys($units), true),
        );

        return new self($row['name'], $start, $end, $active, $units + [
            'milliseconds_visible' => $remainingMilliseconds > 0 && $remainingMilliseconds <= 24 * 60 * 60 * 1000,
            'highlight' => $highlight,
            'leading_zeros' => $leadingZeros,
            'urgent' => $remainingMilliseconds > 0 && $remainingMilliseconds <= 6 * 60 * 60 * 1000,
            'compact' => self::formatCompact($remaining),
        ]);
    }

    private static function formatCompact(int $seconds): string
    {
        return match (true) {
            $seconds >= 24 * 60 * 60 => sprintf(
                '%dd %02dh',
                intdiv($seconds, 24 * 60 * 60),
                intdiv($seconds, 60 * 60) % 24,
            ),
            $seconds >= 60 * 60 => sprintf('%dh %02dm', intdiv($seconds, 60 * 60), intdiv($seconds, 60) % 60),
            $seconds >= 60 => sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60),
            default => sprintf('%ds', $seconds),
        };
    }
}
