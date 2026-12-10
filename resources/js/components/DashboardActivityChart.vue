<script setup lang="ts">
import type { DashboardActivityDay, DashboardMetric } from '@/types';
import { computed, ref } from 'vue';
import { dayLabel } from '@/lib/time';
import { usd } from '@/lib/money';

const props = defineProps<{
    days: DashboardActivityDay[];
    metric: DashboardMetric;
}>();

/**
 * A stacked column chart with no chart library in it.
 *
 * Two things about the drawing are load-bearing. The SVG holds only gridlines and rectangles and is
 * stretched with `preserveAspectRatio="none"`, which would wreck any text or corner radius inside it - so
 * every label, the axis ticks and the tooltip are HTML sitting around the plot, and nothing is rounded.
 * The vertical scale is a fixed 0-100 viewBox whose top is a `niceTop` chosen from the data, so one number
 * converts a value to a height and the four gridlines always land on round figures.
 *
 * Money only ever comes from finished generations, so on the spend metric the refused series is empty by
 * construction rather than by omission, and the caption says so instead of leaving a one-colour chart to
 * be read as missing data.
 */
const SLOT = 24;
const GAP = 6;
const PLOT = 100;

const hovered = ref<number | null>(null);

function stacked(day: DashboardActivityDay): number {
    return props.metric === 'spend'
        ? day.chargedCents
        : day.succeeded + day.failed;
}

const tallest = computed(() =>
    props.days.reduce((peak, day) => Math.max(peak, stacked(day)), 0),
);

/**
 * The step between gridlines: a whole count for generations, and a readable cent figure for money.
 *
 * A quarter of the peak, pushed up to the next 1/2/5 x 10^n. Choosing the step rather than the top is what
 * keeps every tick exact - the axis maximum is always four steps, so no tick label needs rounding.
 */
const step = computed(() => {
    const quarter = tallest.value / 4;

    if (props.metric !== 'spend') {
        return Math.max(1, Math.ceil(quarter));
    }

    const magnitude = 10 ** Math.floor(Math.log10(Math.max(1, quarter)));

    for (const nice of [1, 2, 5, 10]) {
        if (quarter <= nice * magnitude) {
            return nice * magnitude;
        }
    }

    return magnitude * 10;
});

const top = computed(() => step.value * 4);

const ticks = computed(() =>
    [1, 0.75, 0.5, 0.25, 0].map((share) => share * top.value),
);

function tickLabel(value: number): string {
    return props.metric === 'spend'
        ? usd(Math.round(value))
        : String(Math.round(value));
}

const viewWidth = computed(() => Math.max(props.days.length * SLOT, SLOT));

/** A day's two segments, in viewBox units, tallest stack never exceeding the plot. */
function heights(day: DashboardActivityDay) {
    const unit = (value: number) => (value / top.value) * PLOT;
    const finished = unit(
        props.metric === 'spend' ? day.chargedCents : day.succeeded,
    );
    const refused = props.metric === 'spend' ? 0 : unit(day.failed);

    return {
        finished: { y: PLOT - finished, height: finished },
        refused: { y: PLOT - finished - refused, height: refused },
    };
}

function describe(day: DashboardActivityDay): string {
    return `${dayLabel(day.date)}: ${day.succeeded} finished, ${day.failed} refused, ${day.charged}`;
}

const tooltipLeft = computed(() =>
    hovered.value === null
        ? '0%'
        : `${(hovered.value + 0.5) * SLOT * (100 / viewWidth.value)}%`,
);

/**
 * Every seventh day gets a label, so thirty columns stay readable.
 *
 * Counting from the left rather than picking the last index keeps the labels on a stable grid; the final
 * day is always drawn because "how recent is this?" is the one question an axis has to answer.
 */
const labelEvery = computed(() =>
    Math.max(1, Math.ceil(props.days.length / 7)),
);

const isEmpty = computed(() => tallest.value === 0);

const total = computed(() =>
    props.days.reduce((sum, day) => sum + stacked(day), 0),
);

const dailyAverage = computed(() =>
    props.days.length === 0
        ? '0'
        : props.metric === 'spend'
          ? usd(Math.round(total.value / props.days.length))
          : (total.value / props.days.length).toFixed(1),
);
</script>

<template>
    <div v-if="isEmpty" class="flex h-48 items-center justify-center">
        <p class="text-sm text-muted-foreground">
            Nothing finished in this window.
        </p>
    </div>

    <div v-else class="space-y-2">
        <div class="relative pl-12">
            <span
                v-for="tick in ticks"
                :key="tick"
                class="absolute left-0 w-10 -translate-y-1/2 text-right text-xs text-muted-foreground tabular-nums"
                :style="{ top: `${(1 - tick / top) * 100}%` }"
            >
                {{ tickLabel(tick) }}
            </span>

            <div class="relative h-48">
                <svg
                    class="h-full w-full overflow-visible"
                    :viewBox="`0 0 ${viewWidth} ${PLOT}`"
                    preserveAspectRatio="none"
                    aria-hidden="true"
                >
                    <line
                        v-for="tick in ticks"
                        :key="`grid-${tick}`"
                        :x1="0"
                        :x2="viewWidth"
                        :y1="(1 - tick / top) * PLOT"
                        :y2="(1 - tick / top) * PLOT"
                        class="stroke-border"
                        stroke-width="1"
                        vector-effect="non-scaling-stroke"
                    />

                    <template v-for="day in days" :key="day.date">
                        <rect
                            v-if="heights(day).refused.height > 0"
                            :x="days.indexOf(day) * SLOT + GAP / 2"
                            :y="heights(day).refused.y"
                            :width="SLOT - GAP"
                            :height="heights(day).refused.height"
                            class="fill-chart-4"
                        />
                        <rect
                            v-if="heights(day).finished.height > 0"
                            :x="days.indexOf(day) * SLOT + GAP / 2"
                            :y="heights(day).finished.y"
                            :width="SLOT - GAP"
                            :height="heights(day).finished.height"
                            class="fill-chart-1"
                        />
                    </template>

                    <rect
                        v-for="(day, index) in days"
                        :key="`hit-${day.date}`"
                        :x="index * SLOT"
                        y="0"
                        :width="SLOT"
                        :height="PLOT"
                        tabindex="-1"
                        class="fill-transparent"
                        @mouseenter="hovered = index"
                        @mouseleave="hovered = null"
                    >
                        <title>{{ describe(day) }}</title>
                    </rect>
                </svg>

                <div
                    v-if="hovered !== null && days[hovered]"
                    class="pointer-events-none absolute top-2 z-10 -translate-x-1/2 rounded-md border bg-background px-2 py-1 text-xs whitespace-nowrap shadow-sm"
                    :style="{ left: tooltipLeft }"
                >
                    <p class="font-medium">
                        {{ dayLabel(days[hovered].date) }}
                    </p>
                    <p class="text-muted-foreground tabular-nums">
                        {{ days[hovered].succeeded }} finished,
                        {{ days[hovered].failed }} refused
                    </p>
                    <p class="text-muted-foreground tabular-nums">
                        {{ days[hovered].charged }}
                    </p>
                </div>
            </div>
        </div>

        <div class="flex pl-12">
            <div
                v-for="(day, index) in days"
                :key="`label-${day.date}`"
                class="min-w-0 flex-1 truncate text-center text-[10px] text-muted-foreground"
            >
                {{
                    index % labelEvery === 0 || index === days.length - 1
                        ? dayLabel(day.date)
                        : ''
                }}
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 pl-12 text-xs">
            <span class="flex items-center gap-1.5">
                <span class="size-2.5 rounded-sm bg-chart-1"></span>
                Finished
            </span>
            <span v-if="metric !== 'spend'" class="flex items-center gap-1.5">
                <span class="size-2.5 rounded-sm bg-chart-4"></span>
                Refused
            </span>
            <span class="text-muted-foreground">
                Average {{ metric === 'spend' ? 'spent' : 'finished' }} per day
                {{ dailyAverage }}
            </span>
        </div>

        <!-- The same numbers as plain text. A chart is the fastest way to see a shape and the slowest way
             to read a value, and this chart is the only place some of these numbers appear. -->
        <table class="sr-only">
            <caption>
                Daily activity for the window
            </caption>
            <thead>
                <tr>
                    <th scope="col">Day</th>
                    <th scope="col">Finished</th>
                    <th scope="col">Refused</th>
                    <th scope="col">Charged</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="day in days" :key="`row-${day.date}`">
                    <th scope="row">{{ dayLabel(day.date) }}</th>
                    <td>{{ day.succeeded }}</td>
                    <td>{{ day.failed }}</td>
                    <td>{{ day.charged }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
