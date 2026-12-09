<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Gateway\Http;

use Carbon\CarbonImmutable;
use PromptEdit\Pixelforge\DataTransferObjects\PixelforgeUsageReport;
use PromptEdit\Pixelforge\Enums\PixelforgeOutboundKind;
use PromptEdit\Pixelforge\Exceptions\PixelforgeDateRangeTooLong;

/**
 * GET /v1/usage - the provider's own account of what it billed, per UTC day.
 *
 * This is the number the reconciliation command holds the local ledger against, so the two facts
 * that matter are that the window means what the caller meant and that the amounts arrive
 * unrounded. Both are decided here: the dates are truncated to UTC days, because a timestamp would
 * quietly narrow the window to something the caller never asked for, and the limit is checked
 * before the request, because a 422 costs a round trip and a log row for a call that was never
 * going to work.
 */
final class UsageHttpClient extends AbstractHttpClient
{
    /**
     * @throws PixelforgeDateRangeTooLong when the window is wider than the api allows
     * @throws \Illuminate\Http\Client\RequestException on a non-2xx response
     */
    public function daily(CarbonImmutable $from, CarbonImmutable $to): PixelforgeUsageReport
    {
        $start = $from->timezone('UTC')->startOfDay();
        $end = $to->timezone('UTC')->startOfDay();
        $days = (int) floor($start->diffInDays($end)) + 1;

        if ($days < 1 || $days > $this->config->maxUsageDays()) {
            throw PixelforgeDateRangeTooLong::window($days, $this->config->maxUsageDays());
        }

        $response = $this->send(
            kind: PixelforgeOutboundKind::Usage,
            method: 'GET',
            uri: 'usage',
            options: ['query' => [
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
            ]],
        );

        return PixelforgeUsageReport::fromPayload($this->json($response));
    }
}
