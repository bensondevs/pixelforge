<script setup lang="ts">
import type { Trend } from '@/lib/trend';
import type { Component, HTMLAttributes } from 'vue';
import { Minus, TrendingDown, TrendingUp } from '@lucide/vue';
import { computed } from 'vue';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { cn } from '@/lib/utils';

const props = defineProps<{
    label: string;
    value: string;
    caption?: string;
    icon: Component;
    trend?: Trend | null;
    /** The words that make a percentage mean something: "vs previous 14 days". */
    trendNote?: string;
    class?: HTMLAttributes['class'];
}>();

/**
 * One figure, its direction, and the sentence that explains it.
 *
 * Everything here is handed in already formatted. That is deliberate: a cent amount on this app's pages
 * arrives as the string `CreditFormatter` wrote, and a card that divided by 100 or appended a `%` itself
 * would be a second formatting rule that drifts from the first.
 *
 * The arrow carries no colour. "Up" is good for finished images and bad for spend, and a green triangle
 * beside a bill would be the card making a value judgement the page never asked it to. Direction is the
 * information; the reader decides how to feel about it.
 */
const trendIcon = computed(() => {
    if (props.trend?.direction === 'up') {
        return TrendingUp;
    }

    return props.trend?.direction === 'down' ? TrendingDown : Minus;
});
</script>

<template>
    <Card :class="cn('gap-4 py-5', props.class)">
        <CardHeader
            class="flex flex-row items-center justify-between gap-2 px-5"
        >
            <CardDescription class="order-2 text-sm font-medium">
                {{ label }}
            </CardDescription>
            <component
                :is="icon"
                class="order-1 size-4 shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
        </CardHeader>

        <CardContent class="space-y-1 px-5">
            <CardTitle class="text-2xl font-semibold tabular-nums">
                {{ value }}
            </CardTitle>

            <p v-if="caption" class="text-xs text-muted-foreground">
                {{ caption }}
            </p>

            <p
                v-if="trend"
                class="flex items-center gap-1.5 text-xs text-muted-foreground"
            >
                <component
                    :is="trendIcon"
                    class="size-3.5 shrink-0"
                    aria-hidden="true"
                />
                <span v-if="trend.percent" class="font-medium tabular-nums">
                    {{ trend.percent }}
                </span>
                <span v-if="trendNote">{{ trendNote }}</span>
            </p>
        </CardContent>
    </Card>
</template>
