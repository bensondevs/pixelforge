<script setup lang="ts">
import type { SpendDay, SpendTotals, SpendUser } from '@/types';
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
    only: ['days', 'users', 'totals', 'from', 'to'],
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
                </TableRow>
            </TableHeader>

            <TableBody>
                <TableRow v-for="row in days" :key="row.date">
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

        <!-- The honesty clause: nothing on this page asked the provider for its bill, so the comparison
             against GET /v1/usage belongs to `pixelforge:reconcile-usage` and not to these tables. -->
        <div class="space-y-1.5 text-sm text-muted-foreground">
            <p>
                Both columns come from this installation's own rows:
                <code class="font-mono">charged</code> is what left a wallet,
                <code class="font-mono">provider cost</code> is what a provider
                response said it billed. No figure here was checked against
                Pixelforge's own accounting: comparing the two is
                <code class="font-mono">pixelforge:reconcile-usage</code>'s job,
                and that command's numbers are not on this page.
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
