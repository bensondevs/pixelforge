<?php

namespace App\Support;

/**
 * The one place a labelled enum becomes a page's option list.
 *
 * The enums here hand over a `value => label` map, which is the right shape for PHP and the wrong one
 * for JSON: once encoded, the keys turn into data and their order is the serializer's choice rather
 * than the declaration's. The pages iterate `{ value, label }` items, so the conversion lives in one
 * method instead of in every controller that renders a picker - and in no page, which would mean a
 * second copy of the rule in JavaScript.
 */
final class SelectOptions
{
    /**
     * @param  array<string, string>  $options
     * @return list<array{value: string, label: string}>
     */
    public static function fromMap(array $options): array
    {
        $list = [];

        foreach ($options as $value => $label) {
            $list[] = ['value' => (string) $value, 'label' => $label];
        }

        return $list;
    }
}
