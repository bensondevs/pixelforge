<?php

namespace App\Support;

/**
 * Six sentences a person can put their own picture into.
 *
 * They live in PHP rather than in the .vue for the same reason the quality notes do: one copy, reachable
 * by anything that renders the form, and editable without touching a component. Each is a single sentence
 * naming a subject and a treatment, never a dimension or an effort level, because both are picked a few
 * fields below and a starter that argued with them would read like a mistake.
 *
 * None of them carries `[fail]`, `[slow]`, `[blocked]` or `[duplicate]`. Those four are documented on the
 * history page as ways to make the provider do something on purpose, so a starter prompt that contained
 * one would break the first image somebody asked for.
 */
final class PromptSuggestions
{
    /**
     * @return list<array{title: string, prompt: string}>
     */
    public static function all(): array
    {
        return [
            [
                'title' => 'Product on white',
                'prompt' => 'A glass water bottle on a seamless white sweep, lit from above with one soft shadow under the base.',
            ],
            [
                'title' => 'Landscape wallpaper',
                'prompt' => 'A mountain range at first light, low mist collected in the valleys and a clear sky above the ridge.',
            ],
            [
                'title' => 'Isometric city',
                'prompt' => 'An isometric city block cut away at the corners, with rooftop gardens, tiny figures and wet streets reflecting the signs.',
            ],
            [
                'title' => 'Logo mark',
                'prompt' => 'A geometric fox-head mark built from clean curved shapes in two flat colours, centred on a plain background with no text.',
            ],
            [
                'title' => 'Pencil portrait',
                'prompt' => 'A close portrait of a cellist mid-rehearsal, drawn in graphite with visible hatching and a softly smudged background.',
            ],
            [
                'title' => 'Editorial illustration',
                'prompt' => 'A lone figure planting a sapling on a cracked rooftop, drawn as a magazine illustration in flat colour with fine grain.',
            ],
        ];
    }
}
