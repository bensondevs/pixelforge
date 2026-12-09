<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions;

/**
 * The generation, event or image the caller asked for is not on this api key.
 *
 * Pixelforge scopes every object to the key that created it, so a 404 usually means a local id was
 * pointed at the wrong environment rather than that anything was deleted. Failing over would fetch
 * the same nothing from another provider, and retrying is a waste of a queue slot.
 */
final class PixelforgeNotFound extends PixelforgeException {}
