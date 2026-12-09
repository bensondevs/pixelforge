<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\DataTransferObjects;

/**
 * The whole `GET /v1/usage` response for one date range.
 *
 * This is the provider's account of what it billed, day by day in UTC, and the only
 * external yardstick the reconciliation command has. The range is kept as the strings the
 * API echoed back rather than as dates, because the rows it returns are what define the
 * report - a locally recomputed range could disagree with a clamped one and blame the
 * wrong side for the difference.
 */
final readonly class PixelforgeUsageReport
{
    /**
     * @param  list<PixelforgeUsageDay>  $days
     */
    private function __construct(
        public string $startDate,
        public string $endDate,
        public array $days,
        private ?PixelforgeUsageDay $reportedTotal,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload): self
    {
        $days = [];

        foreach (is_array($payload['data'] ?? null) ? $payload['data'] : [] as $row) {
            if (is_array($row)) {
                $days[] = PixelforgeUsageDay::fromPayload($row);
            }
        }

        $total = $payload['total'] ?? null;

        return new self(
            startDate: self::dateString($payload['start_date'] ?? null),
            endDate: self::dateString($payload['end_date'] ?? null),
            days: $days,
            reportedTotal: is_array($total) ? PixelforgeUsageDay::fromPayload($total) : null,
        );
    }

    /**
     * The provider's own total, or the sum of its days when the payload left it out.
     */
    public function total(): PixelforgeUsageDay
    {
        return $this->reportedTotal ?? PixelforgeUsageDay::sum($this->days);
    }

    private static function dateString(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
