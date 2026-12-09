<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\DataTransferObjects;

use PromptEdit\Pixelforge\Enums\PixelforgeErrorCode;

/**
 * The `error` object inside a failed generation.
 *
 * It is stored rather than converted, because the raw code is what has to be reconciled
 * with the provider's own report later. `toEnum()` is the only way to turn it into a
 * decision, and an unlisted code resolves to null instead of being mapped onto a case it
 * merely resembles - guessing here would silently apply someone else's retry policy.
 */
final readonly class PixelforgeGenerationError
{
    private function __construct(
        public string $code,
        public ?string $message,
    ) {}

    /**
     * @param  array<string, mixed>|null  $payload
     */
    public static function fromArray(?array $payload): ?self
    {
        if ($payload === null) {
            return null;
        }

        $code = $payload['code'] ?? null;

        return new self(
            code: is_string($code) ? $code : '',
            message: isset($payload['message']) && is_scalar($payload['message'])
                ? (string) $payload['message']
                : null,
        );
    }

    public function toEnum(): ?PixelforgeErrorCode
    {
        return PixelforgeErrorCode::tryFromProvider($this->code);
    }

    /**
     * @return array{code: string, message: string|null}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'message' => $this->message,
        ];
    }
}
