<script setup lang="ts">
import type { CreditBalance, CreditLedgerItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import BuyCreditsDialog from '@/components/BuyCreditsDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { cn } from '@/lib/utils';
import { usd } from '@/lib/money';
import { index as generationsIndex } from '@/routes/generations';

defineProps<{
    balance: CreditBalance;
    entries: CreditLedgerItem[];
    purchasePresets: number[];
}>();

/**
 * Ledger timestamps in the reader's own locale and time zone.
 *
 * Money is different: every amount on this page arrives as a string the server formatted, because a
 * cent is the same in every locale. A date is not, and `createdAt` is UTC to the second.
 */
const stamp = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
});

function when(iso: string): string {
    return stamp.format(new Date(iso));
}
</script>

<template>
    <Head title="Credits" />

    <h1 class="sr-only">Credits</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Credits"
            description="What is in the wallet, and every movement that got it there."
        />

        <div class="flex flex-wrap items-start justify-between gap-4">
            <Card class="flex-1">
                <CardHeader>
                    <CardTitle>Balance</CardTitle>
                    <CardDescription>
                        Available to spend right now.
                    </CardDescription>
                </CardHeader>

                <CardContent class="space-y-3">
                    <p class="text-3xl font-semibold tabular-nums">
                        {{ balance.formatted }}
                    </p>

                    <p class="text-sm text-muted-foreground">
                        <template v-if="balance.reservedCents > 0">
                            {{ usd(balance.reservedCents) }} is held by
                            generations that have not finished - it is already
                            out of the balance above, not owed on top of it.
                        </template>
                        <template v-else
                            >Nothing is held by a running generation.</template
                        >
                    </p>

                    <p v-if="balance.low" class="text-sm text-destructive">
                        Running low. A hold is taken against the worst case, so
                        the next picture may not fit in what is left.
                    </p>
                </CardContent>
            </Card>

            <BuyCreditsDialog :presets="purchasePresets" />
        </div>

        <Table v-if="entries.length > 0">
            <TableHeader>
                <TableRow>
                    <TableHead>When</TableHead>
                    <TableHead>What</TableHead>
                    <TableHead>Detail</TableHead>
                    <TableHead class="text-right">Amount</TableHead>
                    <TableHead class="text-right">
                        <span class="sr-only">Generation</span>
                    </TableHead>
                </TableRow>
            </TableHeader>

            <TableBody>
                <TableRow v-for="entry in entries" :key="entry.id">
                    <TableCell
                        class="text-sm whitespace-nowrap text-muted-foreground"
                    >
                        {{ when(entry.createdAt) }}
                    </TableCell>

                    <TableCell>{{ entry.label }}</TableCell>

                    <TableCell class="text-sm text-muted-foreground">
                        {{ entry.description ?? '—' }}
                    </TableCell>

                    <!-- The server already signed and formatted this figure, so the page only picks a
                         colour from the sign it can see in `amountCents`. -->
                    <TableCell
                        :class="
                            cn(
                                'text-right tabular-nums',
                                entry.amountCents < 0
                                    ? 'text-muted-foreground'
                                    : 'text-green-700 dark:text-green-400',
                            )
                        "
                    >
                        {{ entry.formattedAmount }}
                    </TableCell>

                    <TableCell class="text-right">
                        <Link
                            v-if="entry.generationId !== null"
                            :href="generationsIndex.url()"
                            class="underline underline-offset-4"
                            >History</Link
                        >
                        <span v-else class="text-muted-foreground">—</span>
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>

        <EmptyState
            v-else
            title="No ledger entries yet"
            description="Every hold, charge, release and top-up is written here. Buying credits adds the first row."
        />

        <p v-if="entries.length > 0" class="text-sm text-muted-foreground">
            The fifty most recent movements. Older rows stay in the ledger.
        </p>
    </div>
</template>
