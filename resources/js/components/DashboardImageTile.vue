<script setup lang="ts">
import type { GenerationRow } from '@/types';
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import GenerationStatusBadge from '@/components/GenerationStatusBadge.vue';
import { timeAgo } from '@/lib/time';
import { show } from '@/routes/generations';

const props = defineProps<{
    row: GenerationRow;
}>();

/**
 * One generation as a square you can click.
 *
 * The picture is the whole point of the tile, so it is the only thing allowed to grow and everything
 * else is pinned: two lines of prompt and then a clipped remainder, because a gallery whose row heights
 * depend on how much someone typed is not a gallery.
 *
 * The absence of a picture is a real state and gets its own glyph, the same pair the history table uses
 * so one iconography covers both pages: `···` while the provider is still working, `—` when there is
 * nothing to show and never will be again. A blank square would read as a broken image.
 */
const charge = computed(() => {
    if (props.row.actual.charged) {
        return props.row.actual.charged;
    }

    // An unsettled row is not free: the estimate is what sits in the hold, so it is shown labelled
    // rather than left out and mistaken for a picture that cost nothing.
    return props.row.estimated.charged
        ? `${props.row.estimated.charged} held`
        : '—';
});

const when = computed(() =>
    timeAgo(props.row.completedAt ?? props.row.createdAt ?? ''),
);
</script>

<template>
    <Link
        :href="show(row)"
        class="group flex flex-col gap-2 rounded-lg border bg-card p-2 transition-colors hover:bg-accent/50 focus-visible:ring-1 focus-visible:ring-ring focus-visible:outline-none"
    >
        <div class="relative aspect-square overflow-hidden rounded-md bg-muted">
            <img
                v-if="row.image.url"
                :src="row.image.url"
                :alt="`Image for: ${row.prompt}`"
                class="size-full object-cover"
                loading="lazy"
            />
            <div
                v-else
                class="flex size-full items-center justify-center border border-dashed text-sm text-muted-foreground"
            >
                {{ row.inProgress ? '···' : '—' }}
            </div>
        </div>

        <p class="line-clamp-2 min-h-8 text-xs leading-4" :title="row.prompt">
            {{ row.prompt }}
        </p>

        <div class="flex items-center justify-between gap-2">
            <GenerationStatusBadge
                :status="row.status"
                :label="row.statusLabel"
            />
            <span
                v-if="row.image.expired"
                class="text-[10px] text-muted-foreground"
                >expired</span
            >
        </div>

        <p class="flex items-baseline justify-between gap-2 text-xs">
            <span class="text-muted-foreground tabular-nums">{{ charge }}</span>
            <span class="text-muted-foreground">{{ when }}</span>
        </p>
    </Link>
</template>
