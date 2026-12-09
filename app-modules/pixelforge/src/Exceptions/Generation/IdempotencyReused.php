<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions\Generation;

use PromptEdit\Pixelforge\Exceptions\ProviderException;

/**
 * The `Idempotency-Key` was already used with a different body.
 *
 * The one failure that must never be retried automatically: the key exists to make a replay safe,
 * so a job that reused it under new parameters would either double-charge or silently replace a
 * generation the user is already looking at. Surfacing it as its own class is what lets the queue
 * fail the job and alert instead of trying again.
 */
final class IdempotencyReused extends ProviderException {}
