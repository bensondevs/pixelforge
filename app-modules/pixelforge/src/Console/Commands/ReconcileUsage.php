<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use PromptEdit\Finance\Support\Money\NanoMoney;
use PromptEdit\Pixelforge\Contracts\ProvidesRecordedDailyCost;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeUsageDay;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeUsageReport;
use PromptEdit\Pixelforge\Gateway\Http\UsageHttpClient;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Throwable;

/**
 * Puts the provider's account of what it billed next to this installation's.
 *
 * Two numbers describe the same money: `GET /v1/usage` says what Pixelforge charged, the local ledger
 * says what was taken from users. When they disagree, one of them is wrong about a bill, and the only
 * way to find that out before an invoice argument is to print both, per UTC day, on a window somebody
 * chose. Days are compared rather than totals because a drift of one day hidden against an
 * opposite drift on another still adds up to a clean summary - and that is the report that lies.
 *
 * The local side arrives through `ProvidesRecordedDailyCost`, so this command is written once: today
 * the binding has nothing recorded and says so, and when the ledger is bound the same run gains drift
 * numbers with no rewrite.
 */
final class ReconcileUsage extends Command
{
    protected $signature = 'pixelforge:reconcile-usage
            {--start= : First UTC day of the window; defaults to 29 days before --end}
            {--end= : Last UTC day of the window; defaults to today}
            {--json : Print the same report as json}';

    protected $description = 'Compare what Pixelforge billed with what this installation recorded';

    /**
     * The default window, in days, counting today.
     */
    private const DEFAULT_DAYS = 30;

    public function handle(UsageHttpClient $usage, ProvidesRecordedDailyCost $recorded): int
    {
        try {
            $end = $this->day('end') ?? CarbonImmutable::now('UTC');
            $start = $this->day('start') ?? $end->subDays(self::DEFAULT_DAYS - 1);
        } catch (InvalidOptionException $invalid) {
            $this->components->error($invalid->getMessage());

            return self::FAILURE;
        }

        if ($start->greaterThan($end)) {
            $this->components->error('The [--start] day [' . $start->format('Y-m-d') . '] is after the [--end] day ['
                . $end->format('Y-m-d') . '].');

            return self::FAILURE;
        }

        try {
            $report = $usage->daily($start, $end);
        } catch (Throwable $failure) {
            $this->components->error('Pixelforge usage could not be read: ' . $failure->getMessage());

            return self::FAILURE;
        }

        $recordedDays = $recorded->dailyNanodollars($start, $end);
        $total = $report->total();
        $rows = $this->rows($report, $recordedDays);
        $hasRecords = $recordedDays !== [];
        $recordedNanodollars = (int) array_sum($recordedDays);
        $drift = $total->cost->toInt() - $recordedNanodollars;

        if ($this->option('json')) {
            return $this->emitJson($start, $end, $total, $rows, $hasRecords, $recordedDays, $recordedNanodollars, $drift);
        }

        $this->line('Pixelforge usage  ' . $start->format('Y-m-d') . ' → ' . $end->format('Y-m-d'));

        $this->table(
            ['date', 'gen', 'provider usd', 'recorded usd', 'drift usd'],
            array_map(
                fn (array $row): array => [
                    (string) $row['date'],
                    (string) $row['generations'],
                    (string) $row['provider_cost_usd'],
                    $hasRecords ? (string) $row['recorded_cost_usd'] : '-',
                    $hasRecords ? (string) $row['drift_usd'] : '-',
                ],
                $rows,
            ),
        );

        $this->line('  provider   ' . $total->generations . ' generations   ' . $total->cost->toUsdString(9) . ' usd');
        $this->line($hasRecords
            ? '  recorded   ' . count($recordedDays) . ' day(s)   ' . NanoMoney::of($recordedNanodollars)->toUsdString(9) . ' usd'
            : '  no local records yet - only the provider side of this comparison exists.');

        if ($hasRecords) {
            if ($drift === 0) {
                $this->components->info('The provider and the local ledger agree; no drift.');
            } else {
                $this->components->error('Drift detected: '
                    . NanoMoney::of(abs($drift))->toUsdString(9) . ' usd '
                    . ($drift > 0 ? 'billed by Pixelforge but not recorded here.' : 'recorded here but never billed.'));
            }
        }

        return $this->exitCode($hasRecords, $drift);
    }

    /**
     * The window option as a UTC day, or null when the caller did not name one.
     *
     * Refusing to guess is the point: a command that quietly widened or shifted the window would print
     * a reconciliation of dates nobody asked about.
     */
    private function day(string $option): ?CarbonImmutable
    {
        $value = $this->option($option);

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC')->startOfDay();
        } catch (Throwable) {
            throw new InvalidOptionException("The [--{$option}] option [{$value}] is not a date.");
        }
    }

    /**
     * One row per UTC day either side mentioned, provider order first.
     *
     * @param  array<string, int>  $recordedDays
     * @return list<array<string, mixed>>
     */
    private function rows(PixelforgeUsageReport $report, array $recordedDays): array
    {
        $rows = [];
        $listed = [];

        foreach ($report->days as $day) {
            $date = $day->date?->format('Y-m-d') ?? '';
            $listed[$date] = true;

            $rows[] = self::row($date, $day->generations, $day->cost->toInt(), $recordedDays[$date] ?? 0);
        }

        // A day this installation charged for that the provider never billed appears nowhere in the
        // provider's own rows, and is the loudest kind of drift there is.
        foreach (array_diff_key($recordedDays, $listed) as $date => $nanodollars) {
            $rows[] = self::row((string) $date, 0, 0, $nanodollars);
        }

        usort($rows, fn (array $left, array $right): int => strcmp((string) $left['date'], (string) $right['date']));

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(string $date, int $generations, int $providerNanodollars, int $recordedNanodollars): array
    {
        return [
            'date' => $date,
            'generations' => $generations,
            'provider_cost_usd' => NanoMoney::of($providerNanodollars)->toUsdString(9),
            'recorded_cost_usd' => NanoMoney::of($recordedNanodollars)->toUsdString(9),
            'drift_usd' => NanoMoney::of($providerNanodollars - $recordedNanodollars)->toUsdString(9),
        ];
    }

    /**
     * The same report for a script, which means nothing but json on stdout.
     *
     * @param  array<string, int>  $recordedDays
     * @param  list<array<string, mixed>>  $rows
     */
    private function emitJson(
        CarbonImmutable $start,
        CarbonImmutable $end,
        PixelforgeUsageDay $total,
        array $rows,
        bool $hasRecords,
        array $recordedDays,
        int $recordedNanodollars,
        int $drift,
    ): int {
        $this->line((string) json_encode([
            'start' => $start->format('Y-m-d'),
            'end' => $end->format('Y-m-d'),
            'local_records' => $hasRecords,
            'provider' => [
                'generations' => $total->generations,
                'tokens' => $total->tokens,
                'cost_usd' => $total->cost->toUsdString(9),
            ],
            'recorded' => $hasRecords ? [
                'days' => count($recordedDays),
                'cost_usd' => NanoMoney::of($recordedNanodollars)->toUsdString(9),
            ] : null,
            'drift_usd' => $hasRecords ? NanoMoney::of($drift)->toUsdString(9) : null,
            'days' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $this->exitCode($hasRecords, $drift);
    }

    /**
     * A reconciliation is a check, so it reports findings the way a check does: non-zero.
     *
     * With nothing recorded there is no second number to disagree with, and exiting non-zero would turn
     * an unfinished Phase 2 into a monitoring alert every time this runs.
     */
    private function exitCode(bool $hasRecords, int $drift): int
    {
        return $hasRecords && $drift !== 0 ? self::FAILURE : self::SUCCESS;
    }
}
