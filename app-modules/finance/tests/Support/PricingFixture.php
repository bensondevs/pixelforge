<?php

declare(strict_types=1);

namespace PromptEdit\Finance\Tests\Support;

use PromptEdit\Finance\Support\Pricing\PricingSnapshot;

/**
 * The provider's pricing document, read from the fixture the tests share.
 *
 * Three test files need the same numbers - the snapshot's own tests, the cache in
 * front of it and the estimator on top of that - and the payload is the contract
 * they all check against, so it is read from one place rather than re-implemented
 * per file. Not a *Test.php file, so the Modules suite does not collect it.
 */
final class PricingFixture
{
    /**
     * @return array<string, mixed>
     */
    public static function payload(): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/pricing.json'), true, flags: JSON_THROW_ON_ERROR);

        return $payload;
    }

    public static function snapshot(): PricingSnapshot
    {
        return PricingSnapshot::fromPayload(self::payload());
    }
}
