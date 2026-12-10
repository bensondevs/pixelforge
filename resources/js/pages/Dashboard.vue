<script setup lang="ts">
import type {
    CreditLedgerItem,
    DashboardActivityDay,
    DashboardLifetime,
    DashboardMetric,
    DashboardTotals,
    GenerationRow,
} from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    CircleCheck,
    Coins,
    Images,
    Plus,
    TriangleAlert,
    Wallet,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import DashboardActivityChart from '@/components/DashboardActivityChart.vue';
import DashboardImageTile from '@/components/DashboardImageTile.vue';
import DashboardStatCard from '@/components/DashboardStatCard.vue';
import EmptyState from '@/components/EmptyState.vue';
import GenerationStatusBadge from '@/components/GenerationStatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardAction,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useGenerationPolling } from '@/composables/useGenerationPolling';
import { cn } from '@/lib/utils';
import { usd } from '@/lib/money';
import { timeAgo } from '@/lib/time';
import { trend } from '@/lib/trend';
import { dashboard } from '@/routes';
import { index as creditsIndex } from '@/routes/credits';
import {
    create as generatePage,
    index as generationsIndex,
    show,
} from '@/routes/generations';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Dashboard',
                href: dashboard(),
            },
        ],
    },
});

const props = defineProps<{
    range: number;
    from: string;
    to: string;
    activity: DashboardActivityDay[];
    window: DashboardTotals;
    previous: DashboardTotals;
    lifetime: DashboardLifetime;
    recent: GenerationRow[];
    running: GenerationRow[];
    ledger: CreditLedgerItem[];
}>();

const page = usePage();
const credits = computed(() => page.props.credits);

/**
 * The three windows on offer, and the only two things worth plotting.
 *
 * Both lists mirror the server: `range` is validated against the same three numbers, and the metric
 * names the column of `activity` the chart reads. Nothing here computes a default - a page that offered
 * a length the controller refused would reload into a validation error.
 */
const RANGES = [7, 14, 30];
const METRICS: { value: DashboardMetric; label: string }[] = [
    { value: 'generations', label: 'Images' },
    { value: 'spend', label: 'Spend' },
];

const metric = ref<DashboardMetric>('generations');

/**
 * What a different window length actually changes.
 *
 * The gallery, the in-flight list and the ledger are not windowed at all, so switching from a fortnight
 * to a week refetches the six props that are rather than the page. `credits` is shared and unchanged
 * too, which is why it is not in the list - a reload that dropped it would blank the header balance.
 */
const WINDOW_PROPS = ['range', 'from', 'to', 'activity', 'window', 'previous'];

function chooseRange(days: number): void {
    if (days === props.range) {
        return;
    }

    router.get(dashboard.url({ query: { range: days } }), {
        only: WINDOW_PROPS,
        preserveScroll: true,
    });
}

/**
 * "Good evening, Benson" - from the reader's clock, not the server's.
 *
 * A greeting is the one thing on this page that is genuinely about the person looking at it rather than
 * about their data, and the server has no idea what hour it is where they are.
 */
const greeting = computed(() => {
    const hour = new Date().getHours();
    const part =
        hour < 12
            ? 'Good morning'
            : hour < 18
              ? 'Good afternoon'
              : 'Good evening';
    const name = page.props.auth.user.name.trim().split(/\s+/)[0];

    return name === '' ? part : `${part}, ${name}`;
});

/** Images and refusals only: a generation still running has no outcome to be a percentage of. */
const settled = computed(() => props.window.succeeded + props.window.failed);

/**
 * The rate, or a dash when there is nothing to rate.
 *
 * Zero settled rows is not a zero percent success rate, and printing 100% because the denominator
 * vanished would be the same lie in the other direction. The card says "nothing finished yet" instead.
 */
const successRate = computed(() =>
    settled.value === 0
        ? '—'
        : `${Math.round((props.window.succeeded / settled.value) * 100)}%`,
);

const successCaption = computed(() =>
    settled.value === 0
        ? 'Nothing has finished in this window yet.'
        : `${props.window.failed} refused of ${settled.value} that finished`,
);

const balanceCaption = computed(() => {
    const held = credits.value?.reservedCents ?? 0;

    if (held === 0) {
        return props.running.length === 0
            ? 'Nothing is being held right now.'
            : 'A hold is being settled as we speak.';
    }

    return `${usd(held)} held against ${props.window.running} running`;
});

/** In flight on this account right now, which is what the page polls and the header counts. */
const { polling } = useGenerationPolling(() => props.running, {
    only: ['running', 'window', 'activity', 'lifetime', 'recent', 'credits'],
});

const isEmptyAccount = computed(() => props.lifetime.generations === 0);

const spendTrend = computed(() =>
    trend(props.window.chargedCents, props.previous.chargedCents),
);

const finishedTrend = computed(() =>
    trend(props.window.succeeded, props.previous.succeeded),
);

/** Ledger stamps in the reader's locale; the credits page formats the same column the same way. */
const stamp = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});

function when(iso: string): string {
    return stamp.format(new Date(iso));
}

function asked(row: GenerationRow): string {
    return row.createdAt === null ? '—' : timeAgo(row.createdAt);
}
</script>

<template>
    <Head title="Dashboard" />

    <h1 class="sr-only">Dashboard</h1>

    <div class="space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                variant="small"
                :title="greeting"
                :description="`${window.running} running · ${credits?.formatted ?? '—'} available`"
            />

            <div class="flex flex-wrap items-center gap-2">
                <Button as-child>
                    <Link :href="generatePage()">
                        <Plus />
                        New generation
                    </Link>
                </Button>

                <Button as-child variant="outline">
                    <Link :href="generationsIndex.url()">View history</Link>
                </Button>
            </div>
        </div>

        <!-- The server decided what "low" means against finance.low_balance_cents, so this page reads a
             flag rather than comparing cents and inventing its own threshold. -->
        <Alert v-if="credits?.low">
            <TriangleAlert class="size-4" />
            <AlertTitle>Running low</AlertTitle>
            <AlertDescription>
                <p>
                    A hold is taken against the worst case, so the next picture
                    may not fit in what is left.
                    <Link
                        :href="creditsIndex.url()"
                        class="underline underline-offset-4"
                        >Add credits</Link
                    >
                    before it fails for want of a cent.
                </p>
            </AlertDescription>
        </Alert>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <DashboardStatCard
                label="Credits available"
                :value="credits?.formatted ?? '—'"
                :caption="balanceCaption"
                :icon="Wallet"
            />

            <DashboardStatCard
                :label="`Spent in ${range} days`"
                :value="window.charged"
                :caption="`${window.generations} generations asked for`"
                :icon="Coins"
                :trend="spendTrend"
                :trend-note="`vs previous ${range} days`"
            />

            <DashboardStatCard
                :label="`Finished in ${range} days`"
                :value="String(window.succeeded)"
                :caption="`${window.running} still running`"
                :icon="Images"
                :trend="finishedTrend"
                :trend-note="`vs previous ${range} days`"
            />

            <DashboardStatCard
                :label="`Success rate (${range} days)`"
                :value="successRate"
                :caption="successCaption"
                :icon="CircleCheck"
            />
        </div>

        <EmptyState
            v-if="isEmptyAccount"
            title="Nothing generated yet"
            description="This account has not asked for a picture. Three steps and the page above fills in:"
        >
            <Button as-child size="sm">
                <Link :href="creditsIndex.url()">Add credits</Link>
            </Button>
            <Button as-child size="sm" variant="outline">
                <Link :href="generatePage()">Write a prompt</Link>
            </Button>
            <Button as-child size="sm" variant="outline">
                <Link :href="generationsIndex.url()">Check history</Link>
            </Button>
        </EmptyState>

        <p v-if="isEmptyAccount" class="text-sm text-muted-foreground">
            The provider reads four keywords inside a prompt, which is the
            honest way to see a failure or a slow one on purpose:
            <code
                v-for="keyword in [
                    '[fail]',
                    '[slow]',
                    '[blocked]',
                    '[duplicate]',
                ]"
                :key="keyword"
                class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs"
                >{{ keyword }}</code
            >
        </p>

        <div v-else class="grid gap-4 xl:grid-cols-3">
            <Card class="xl:col-span-2">
                <CardHeader>
                    <CardTitle>
                        {{ metric === 'spend' ? 'Spend' : 'Activity' }} by day
                    </CardTitle>
                    <CardDescription>
                        {{ from }} to {{ to }}, counted in UTC days
                    </CardDescription>

                    <CardAction class="flex flex-wrap items-center gap-2">
                        <div
                            class="flex items-center gap-1 rounded-md border p-0.5"
                        >
                            <Button
                                v-for="days in RANGES"
                                :key="`range-${days}`"
                                variant="ghost"
                                size="sm"
                                :class="
                                    cn(
                                        'px-2 text-xs',
                                        days === range &&
                                            'bg-muted text-foreground',
                                    )
                                "
                                :aria-pressed="days === range"
                                @click="chooseRange(days)"
                            >
                                {{ days }}d
                            </Button>
                        </div>

                        <div
                            class="flex items-center gap-1 rounded-md border p-0.5"
                        >
                            <Button
                                v-for="option in METRICS"
                                :key="`metric-${option.value}`"
                                variant="ghost"
                                size="sm"
                                :class="
                                    cn(
                                        'px-2 text-xs',
                                        option.value === metric &&
                                            'bg-muted text-foreground',
                                    )
                                "
                                :aria-pressed="option.value === metric"
                                @click="metric = option.value"
                            >
                                {{ option.label }}
                            </Button>
                        </div>
                    </CardAction>
                </CardHeader>

                <CardContent>
                    <DashboardActivityChart :days="activity" :metric="metric" />
                </CardContent>
            </Card>

            <div class="space-y-4">
                <Card>
                    <CardHeader>
                        <CardTitle>In flight</CardTitle>
                        <CardDescription>
                            {{
                                running.length === 0
                                    ? 'Nothing is waiting on the provider.'
                                    : `${running.length} of ${window.running} still being drawn`
                            }}
                        </CardDescription>
                    </CardHeader>

                    <CardContent class="space-y-3">
                        <p v-if="polling" class="text-xs text-muted-foreground">
                            Updating while a generation is still running.
                        </p>

                        <ul v-if="running.length > 0" class="space-y-3">
                            <li v-for="row in running" :key="row.uuid">
                                <Link
                                    :href="show(row)"
                                    class="flex items-center gap-3 rounded-md p-1 transition-colors hover:bg-accent/50 focus-visible:ring-1 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    <img
                                        v-if="row.image.url"
                                        :src="row.image.url"
                                        :alt="`Image for: ${row.prompt}`"
                                        class="size-10 shrink-0 rounded-md border object-cover"
                                        loading="lazy"
                                    />
                                    <div
                                        v-else
                                        class="flex size-10 shrink-0 items-center justify-center rounded-md border border-dashed bg-muted text-xs text-muted-foreground"
                                    >
                                        ···
                                    </div>

                                    <span class="min-w-0 flex-1">
                                        <span
                                            class="block truncate text-sm"
                                            :title="row.prompt"
                                            >{{ row.prompt }}</span
                                        >
                                        <span
                                            class="block text-xs text-muted-foreground"
                                            >asked {{ asked(row) }}</span
                                        >
                                    </span>

                                    <GenerationStatusBadge
                                        :status="row.status"
                                        :label="row.statusLabel"
                                    />
                                </Link>
                            </li>
                        </ul>

                        <p v-else class="text-sm text-muted-foreground">
                            Every picture this account asked for has an answer.
                        </p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Credit activity</CardTitle>
                        <CardDescription>
                            The last five movements of the wallet
                        </CardDescription>
                    </CardHeader>

                    <CardContent class="space-y-3">
                        <ul v-if="ledger.length > 0" class="space-y-3">
                            <li
                                v-for="entry in ledger"
                                :key="entry.id"
                                class="flex items-baseline justify-between gap-3 text-sm"
                            >
                                <span class="min-w-0">
                                    <span class="block truncate">{{
                                        entry.label
                                    }}</span>
                                    <span
                                        class="block text-xs text-muted-foreground"
                                        >{{ when(entry.createdAt) }}</span
                                    >
                                </span>

                                <!-- Already signed by the server: '+$25.00', '-$0.16'. Nothing here works
                                     out a direction from the integer. -->
                                <span class="shrink-0 tabular-nums">{{
                                    entry.formattedAmount
                                }}</span>
                            </li>
                        </ul>

                        <p v-else class="text-sm text-muted-foreground">
                            No movement yet. Buying credits writes the first
                            row.
                        </p>

                        <Button
                            as-child
                            variant="outline"
                            size="sm"
                            class="w-full"
                        >
                            <Link :href="creditsIndex.url()">View ledger</Link>
                        </Button>
                    </CardContent>
                </Card>
            </div>

            <Card class="xl:col-span-3">
                <CardHeader>
                    <CardTitle>Recent images</CardTitle>
                    <CardDescription>
                        The last eight things this account asked for, whatever
                        became of them
                    </CardDescription>

                    <CardAction>
                        <Link
                            :href="generationsIndex.url()"
                            class="text-sm underline underline-offset-4"
                            >View all</Link
                        >
                    </CardAction>
                </CardHeader>

                <CardContent>
                    <div
                        class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4"
                    >
                        <DashboardImageTile
                            v-for="row in recent"
                            :key="row.uuid"
                            :row="row"
                        />
                    </div>
                </CardContent>
            </Card>
        </div>
    </div>
</template>
