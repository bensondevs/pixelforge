<?php

declare(strict_types=1);

namespace PromptEdit\Pixelforge\Exceptions;

/**
 * Pixelforge will not draw this prompt.
 *
 * Worth its own class because the answer has to reach the user: a policy refusal looks identical
 * to a transport failure in a log, and a retry wastes nothing compared with telling someone their
 * prompt was rejected and leaving them waiting for it.
 */
final class PixelforgeContentBlocked extends PixelforgeException {}
