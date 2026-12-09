<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge;

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Laravel\Ai\Contracts\Gateway\ImageGateway;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use Laravel\Ai\Providers\Concerns\GeneratesImages;
use Laravel\Ai\Providers\Concerns\HasImageGateway;
use Laravel\Ai\Providers\Provider;
use PromptEdit\Pixelforge\Gateway\PixelforgeImageGateway;
use PromptEdit\Pixelforge\Support\PixelforgeConfig;

/**
 * The Pixelforge provider the AI SDK hands to `Image::of(...)->generate('pixelforge')`.
 *
 * It carries no request logic of its own. Its job is to tell the SDK what this provider can do
 * (images), what it is called by default (`pixelforge-image-1`), how the SDK's portable vocabulary
 * translates into Pixelforge's (`3:2` becomes `1536x1024`), and where to find the gateway that does
 * the actual work. Everything that touches the wire lives behind that gateway, which is what lets
 * `Ai::fake()` and the container bindings stay in charge of behaviour.
 */
final class PixelforgeProvider extends Provider implements ImageProvider
{
    use GeneratesImages;
    use HasImageGateway;

    /**
     * @param  array<string, mixed>  $config  this provider's config/ai.php block, plus its name
     */
    public function __construct(array $config, Dispatcher $events)
    {
        // The parent constructor exists for providers that route every modality through one shared
        // gateway. Pixelforge has exactly one, and it comes out of the container with its clients
        // and configuration already wired, so there is nothing to hand up - the same shortcut
        // `OpenAiCompatibleProvider` takes. `$gateway` stays uninitialised on purpose: reaching for
        // it would be a bug in this class, not a code path.
        $this->config = $config;
        $this->events = $events;
    }

    /**
     * Get the credentials for the underlying AI provider.
     */
    #[\Override]
    public function providerCredentials(): array
    {
        return ['key' => $this->config['key'] ?? null];
    }

    /**
     * Get the provider's image gateway.
     */
    public function imageGateway(): ImageGateway
    {
        return $this->imageGateway ??= Container::getInstance()->make(PixelforgeImageGateway::class);
    }

    /**
     * Get the name of the default image model.
     *
     * A local label: the model is configured per environment rather than chosen per image, and
     * Pixelforge rejects an undocumented `model` key in the body, so the gateway never sends this.
     */
    public function defaultImageModel(): string
    {
        $model = Arr::get($this->config, 'model');

        return is_string($model) && filled($model) ? $model : PixelforgeConfig::DEFAULT_MODEL;
    }

    /**
     * Get the default / normalized image options for the provider.
     *
     * The SDK's fluent builder speaks in aspect ratios (`->landscape()`), Pixelforge in pixel
     * dimensions, and anything else the caller passed is taken to be a dimension already - the
     * three documented ratios are the only ones worth translating.
     *
     * @param  'low'|'medium'|'high'|null  $quality
     * @return array<string, string>
     */
    public function defaultImageOptions(?string $size = null, ?string $quality = null): array
    {
        return array_filter([
            'size' => match ($size) {
                '1:1' => '1024x1024',
                '3:2' => '1536x1024',
                '2:3' => '1024x1536',
                default => $size,
            },
            'quality' => $quality,
        ]);
    }
}
