<script setup lang="ts">
import type { BadgeVariants } from '@/components/ui/badge';
import type { GenerationStatusValue } from '@/types';
import { Badge } from '@/components/ui/badge';
import { Spinner } from '@/components/ui/spinner';
import { computed } from 'vue';

const props = defineProps<{
    status: GenerationStatusValue;
    label: string;
}>();

/**
 * Colour per status, and colour only.
 *
 * The words come from the server's `statusLabel`, never from here: `GenerationStatus::label()` is
 * the one copy of that text, and a second one in a Vue file is a translation that can only drift.
 * The two in-between states share a tone because a reader cannot tell "not started yet" from
 * "started, no slot yet" from a swatch - the label does that, and the spinner says the rest.
 */
const tones: Record<
    GenerationStatusValue,
    { variant?: BadgeVariants['variant']; class?: string; spin?: boolean }
> = {
    submitting: {
        class: 'border-zinc-500/30 bg-zinc-500/15 text-zinc-700 dark:text-zinc-300',
    },
    queued: {
        class: 'border-zinc-500/30 bg-zinc-500/15 text-zinc-700 dark:text-zinc-300',
    },
    processing: {
        class: 'border-blue-500/30 bg-blue-500/15 text-blue-700 dark:text-blue-300',
        spin: true,
    },
    succeeded: {
        class: 'border-green-600/30 bg-green-600/15 text-green-700 dark:text-green-300',
    },
    failed: { variant: 'destructive' },
};

const tone = computed(() => tones[props.status]);
</script>

<template>
    <Badge :variant="tone.variant" :class="tone.class">
        <Spinner v-if="tone.spin" />
        {{ label }}
    </Badge>
</template>
