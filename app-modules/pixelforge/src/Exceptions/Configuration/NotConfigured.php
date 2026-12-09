<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions\Configuration;

use PromptEdit\Pixelforge\Exceptions\ProviderException;

/**
 * Pixelforge cannot be talked to because this installation is not configured for it.
 *
 * The whole list of what is missing goes into the message, because the failure shows up in
 * a queue worker log or an artisan command where nobody can see the config file - and a
 * generation that never got submitted still cost the user a hold they now have to wait for
 * someone to release.
 */
final class NotConfigured extends ProviderException
{
    /**
     * The configuration key that would need setting, mapped to the environment variable
     * behind it so the message is actionable wherever it is logged.
     *
     * @var array<string, string>
     */
    private const array ENV_VARS = [
        'key' => 'PIXELFORGE_API_KEY',
        'url' => 'PIXELFORGE_BASE_URL',
        'webhook_secret' => 'PIXELFORGE_WEBHOOK_SECRET',
    ];

    /**
     * @var list<string>
     */
    private readonly array $missingKeys;

    /**
     * @param  list<string>  $missingKeys
     */
    public function __construct(string $message, array $missingKeys = [])
    {
        parent::__construct($message);

        $this->missingKeys = $missingKeys;
    }

    /**
     * @param  list<string>  $missingKeys
     */
    public static function missing(array $missingKeys): self
    {
        $described = array_map(
            fn (string $key): string => isset(self::ENV_VARS[$key])
                ? $key . ' (' . self::ENV_VARS[$key] . ')'
                : $key,
            $missingKeys,
        );

        return new self(
            'Pixelforge is not configured; missing [' . implode(', ', $described) . '].',
            $missingKeys,
        );
    }

    /**
     * @return list<string>
     */
    public function missingKeys(): array
    {
        return $this->missingKeys;
    }
}
