<script setup lang="ts">
import type {
    SpendDay,
    SpendReconciliation,
    SpendTotals,
    SpendUsageCheck,
    SpendUser,
} from '@/types';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { cn } from '@/lib/utils';
import { report as reportRoute } from '@/routes/admin';

const props = defineProps<{
    days: SpendDay[];
    users: SpendUser[];
    totals: SpendTotals;
    reconciliation: SpendReconciliation;
    from: string;
    to: string;
}>();

/**
 * The two inputs are seeded from the window the page was rendered with, not from today: `from`/`to`
 * come back as props precisely so a reload of `/admin/report?from=…` shows the days it is reporting.
 */
const fromInput = ref(props.from);
const toInput = ref(props.to);

const page = usePage();
const pageErrors = computed(() => page.props.errors);

/** Everything the window can change, so picking a day refetches the report and not the whole layout. */
const VISIT = {
    only: ['days', 'users', 'totals', 'reconciliation', 'from', 'to'],
    preserveScroll: true,
};

function applyWindow(): void {
    if (fromInput.value === props.from && toInput.value === props.to) {
        return;
    }

    router.get(
        reportRoute.url({
            query: { from: fromInput.value, to: toInput.value },
        }),
        VISIT,
    );
}

function resetWindow(): void {
    router.get(reportRoute.url(), VISIT);
}

// A reload can answer with a different window than the one that was asked for: a bare url means the
// last thirty days, and a half-filled pair means the server picked the missing endpoint. So the
// inputs follow the props rather than the other way round.
watch(
    () => [props.from, props.to],
    ([from, to]) => {
        fromInput.value = from;
        toInput.value = to;
    },
);

/** A day that cost more than it charged is the only row worth colouring. See the note under the tables. */
function inTheRed(row: SpendTotals): boolean {
    return row.profitCents < 0;
}

/**
 * The days the reconcile run compared, keyed by the label both tables already use.
 *
 * A join in the browser rather than in the query, because the two sides come from two sources - the
 * spend from `generations`, the comparison from a scheduled command - and a day only appears on the
 * left when somebody used the site.
 */
const dayRows = computed(() => {
    const checks = new Map<string, SpendUsageCheck>(
        props.reconciliation.days.map((check) => [check.date, check]),
    );

    return props.days.map((day) => ({
        ...day,
        check: checks.get(day.date) ?? null,
    }));
});

/**
 * Nanodollars as this page prints them: the sign outside the symbol, the way `CreditFormatter::usd()`
 * writes a cent amount. A drift is the one figure here that can come back negative, and `$-0.02` is not
 * how this app spells a negative.
 */
function nano(label: string): string {
    return label.startsWith('-') ? `-$${label.slice(1)}` : `$${label}`;
}

/** Only a day that disagrees is coloured; an agreement should not borrow the red of a problem. */
function drifted(check: SpendUsageCheck | null): boolean {
    return check !== null && check.driftNanodollars !== 0;
}

/** What an unreconciled day looks like in a cell: nothing claimed, nothing compared. */
const NO_CHECK = '—';

/** The provider's own claim for the day, or the dash for a day the run never wrote. */
function billed(check: SpendUsageCheck | null): string {
    return check === null ? NO_CHECK : nano(check.providerCostUsd);
}

/** The same day's drift, sign and all: which side is short is the finding, not how far off. */
function driftLabel(check: SpendUsageCheck | null): string {
    return check === null ? NO_CHECK : nano(check.driftUsd);
}

/**
 * The one sentence about the provider's side of the money, and it is written here rather than in the
 * markup because the date has to be cut out of an ISO string: parsing it into a `Date` would move the
 * comparison into the reader's own time zone, and the check ran at 00:20 UTC.
 */
const reconciliationNote = computed(() => {
    const checkedAt = props.reconciliation.lastCheckedAt;

    return checkedAt === null
        ? 'No day in this window has been compared with the Pixelforge bill yet. ' +
              'The check runs at 00:20 UTC, once PIXELFORGE_API_KEY is set.'
        : `Days above were compared with the Pixelforge bill, most recently at ${checkedAt.slice(11, 16)} UTC on ${checkedAt.slice(0, 10)}.`;
});
</script>

<template>
    <Head title="Spend report" />

    <h1 class="sr-only">Spend report</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Spend report"
            description="What this installation charged, and what the provider charged it, over a window of UTC days."
        />

        <div class="flex flex-wrap items-end gap-4">
            <div class="grid gap-2">
                <Label for="from">From</Label>
                <Input
                    id="from"
                    v-model="fromInput"
                    type="date"
                    class="w-44"
                    :max="toInput || undefined"
                    @change="applyWindow"
                />
            </div>

            <div class="grid gap-2">
                <Label for="to">To</Label>
                <Input
                    id="to"
                    v-model="toInput"
                    type="date"
                    class="w-44"
                    :min="fromInput || undefined"
                    @change="applyWindow"
                />
            </div>

            <Button variant="ghost" size="sm" @click="resetWindow">
                Last 30 days
            </Button>
        </div>

        <InputError :message="pageErrors.from" />

        <InputError :message="pageErrors.to" />

        <Card>
            <CardHeader>
                <CardTitle class="tabular-nums">
                    {{ from }} to {{ to }}
                </CardTitle>
            </CardHeader>

            <CardContent class="grid gap-4 sm:grid-cols-4">
                <div>
                    <p class="text-xs text-muted-foreground">Generations</p>
                    <p class="text-lg font-medium tabular-nums">
                        {{ totals.generations }}
                    </p>
                </div>

                <div>
                    <p class="text-xs text-muted-foreground">Charged</p>
                    <p class="text-lg font-medium tabular-nums">
                        {{ totals.charged }}
                    </p>
                </div>

                <div>
                    <p class="text-xs text-muted-foreground">Provider cost</p>
                    <p class="text-lg font-medium tabular-nums">
                        ${{ totals.providerCostUsd }}
                    </p>
                </div>

                <div>
                    <p class="text-xs text-muted-foreground">Margin</p>
                    <p
                        :class="
                            cn(
                                'text-lg font-medium tabular-nums',
                                inTheRed(totals) && 'text-destructive',
                            )
                        "
                    >
                        {{ totals.profit }}
                    </p>
                </div>
            </CardContent>
        </Card>

        <Table v-if="days.length > 0">
            <TableHeader>
                <TableRow>
                    <TableHead>UTC day</TableHead>
                    <TableHead class="text-right">Generations</TableHead>
                    <TableHead class="text-right">Charged</TableHead>
                    <TableHead class="text-right">Provider cost</TableHead>
                    <TableHead class="text-right">Margin</TableHead>
                    <TableHead class="text-right">Provider bill</TableHead>
                    <TableHead class="text-right">Drift</TableHead>
                </TableRow>
            </TableHeader>

            <TableBody>
                <TableRow v-for="row in dayRows" :key="row.date">
                    <!-- Printed as written: this is a bucket label the query grouped on, so parsing it
                         as an instant would re-bucket it in the browser's own time zone. -->
                    <TableCell class="whitespace-nowrap tabular-nums">
                        {{ row.date }}
                    </TableCell>

                    <TableCell class="text-right tabular-nums">
                        {{ row.generations }}
                    </TableCell>

                    <TableCell class="text-right tabular-nums">
                        {{ row.charged }}
                    </TableCell>

                    <TableCell class="text-right tabular-nums">
                        ${{ row.providerCostUsd }}
                    </TableCell>

                    <TableCell
                        :class="
                            cn(
                                'text-right tabular-nums',
                                inTheRed(row) && 'text-destructive',
                            )
                        "
                    >
                        {{ row.profit }}
                    </TableCell>

                    <!-- What the provider's own endpoint says it billed for the day, from the table the
                         scheduled comparison writes. A day nobody compared shows a dash rather than a
                         zero: "the provider billed nothing" and "nobody checked" are different findings
                         and only the second one asks for a look. -->
                    <TableCell class="text-right tabular-nums">
                        {{ billed(row.check) }}
                    </TableCell>

                    <TableCell
                        :class="
                            cn(
                                'text-right tabular-nums',
                                drifted(row.check) && 'text-destructive',
                            )
                        "
                    >
                        {{ driftLabel(row.check) }}
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>

        <EmptyState
            v-else
            title="Nothing settled in this window"
            description="Only generations that succeeded and were charged appear here. Failed ones had their hold released, so they contributed to neither column, and running ones have not finished spending."
        />

        <Table v-if="users.length > 0">
            <TableHeader>
                <TableRow>
                    <TableHead>Account</TableHead>
                    <TableHead class="text-right">Generations</TableHead>
                    <TableHead class="text-right">Charged</TableHead>
                    <TableHead class="text-right">Provider cost</TableHead>
                    <TableHead class="text-right">Margin</TableHead>
                </TableRow>
            </TableHeader>

            <TableBody>
                <TableRow v-for="row in users" :key="row.id">
                    <TableCell>
                        <p>{{ row.name }}</p>
                        <p class="text-sm text-muted-foreground">
                            {{ row.email }}
                        </p>
                    </TableCell>

                    <TableCell class="text-right tabular-nums">
                        {{ row.generations }}
                    </TableCell>

                    <TableCell class="text-right tabular-nums">
                        {{ row.charged }}
                    </TableCell>

                    <TableCell class="text-right tabular-nums">
                        ${{ row.providerCostUsd }}
                    </TableCell>

                    <TableCell
                        :class="
                            cn(
                                'text-right tabular-nums',
                                inTheRed(row) && 'text-destructive',
                            )
                        "
                    >
                        {{ row.profit }}
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>

        <!-- The honesty clause, now with the provider's side of the money in it: the fetch still never
             happens here, because the comparison was made by the scheduled command and is read out of
             the table it keeps. -->
        <div class="space-y-1.5 text-sm text-muted-foreground">
            <p>
                Both spend columns come from this installation's own rows:
                <code class="font-mono">charged</code> is what left a wallet,
                <code class="font-mono">provider cost</code> is what a provider
                response said it billed.
                {{ reconciliationNote }}
            </p>

            <p>
                The drift is the provider's bill minus this installation's
                recorded cost, so a positive one means the provider says it
                billed more than the ledger shows and a negative one means the
                reverse. It is an investigation rather than an invoice: the
                provider's numbers arrive a day late and only cover days the
                command has actually compared, which is why an unchecked day
                shows a dash and not an agreement.
            </p>

            <p>
                A margin goes red when a day or an account cost more than it
                charged - the one disagreement the pricing rules cannot explain
                away, since every charge is rounded up from its own cost and a
                window that sums those charges can only come out ahead of the
                window's cost rounded once. A day that merely looks thin is a
                rounding artifact, not a finding, so it stays uncoloured.
            </p>
        </div>
    </div>
</template>
