<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Gateway\Http;

use Carbon\CarbonImmutable;
use PromptEdit\Pixelforge\DataTransferObjects\Usage\UsageReport;
use PromptEdit\Pixelforge\Enums\OutboundKind;
use PromptEdit\Pixelforge\Exceptions\Validation\DateRangeTooLong;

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
     * @throws DateRangeTooLong when the window is wider than the api allows
     * @throws \Illuminate\Http\Client\RequestException on a non-2xx response
     */
    public function daily(CarbonImmutable $from, CarbonImmutable $to): UsageReport
    {
        $start = $from->timezone('UTC')->startOfDay();
        $end = $to->timezone('UTC')->startOfDay();

        $days = (int) floor($start->diffInDays($end)) + 1;

        if ($days < 1 || $days > $this->config->maxUsageDays()) {
            throw DateRangeTooLong::window(
                days: $days,
                limit: $this->config->maxUsageDays(),
            );
        }

        $response = $this->send(
            kind: OutboundKind::Usage,
            method: 'GET',
            uri: 'usage',
            options: [
                'query' => [
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                ],
            ],
        );

        $payload = $this->json($response);

        return UsageReport::fromPayload($payload);
    }
}
