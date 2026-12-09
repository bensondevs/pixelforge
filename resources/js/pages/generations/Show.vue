<script setup lang="ts">
import type { GenerationRow } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import GenerationStatusBadge from '@/components/GenerationStatusBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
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
import { useGenerationPolling } from '@/composables/useGenerationPolling';
import { index as generationsIndex } from '@/routes/generations';

const props = defineProps<{
    generation: GenerationRow;
}>();

const row = computed(() => props.generation);

// The same guard as the list, on one row: a generation opened while it is still running has to move
// on its own, or the page shows a queue that finished ten seconds ago.
useGenerationPolling(() => [props.generation], { only: ['generation'] });
</script>

<template>
    <Head :title="`Generation ${row.uuid.slice(0, 8)}`" />

    <h1 class="sr-only">Generation detail</h1>

    <div class="space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                variant="small"
                title="Generation"
                description="What was asked for, what it cost and whether it came back."
            />

            <Button as-child variant="outline" size="sm">
                <Link :href="generationsIndex.url()">Back to history</Link>
            </Button>
        </div>

        <div class="grid gap-6 lg:grid-cols-2">
            <Card>
                <CardHeader>
                    <CardTitle>Picture</CardTitle>
                    <CardDescription>
                        <GenerationStatusBadge
                            :status="row.status"
                            :label="row.statusLabel"
                        />
                    </CardDescription>
                </CardHeader>

                <CardContent>
                    <img
                        v-if="row.image.url"
                        :src="row.image.url"
                        :alt="`Image for: ${row.prompt}`"
                        class="w-full rounded-lg border object-contain"
                    />

                    <p
                        v-else-if="row.image.expired"
                        class="rounded-lg border border-dashed p-8 text-center text-sm text-muted-foreground"
                    >
                        This app never kept a copy, and the provider's link has
                        expired - the picture is gone, the charge is not.
                    </p>

                    <p
                        v-else
                        class="rounded-lg border border-dashed p-8 text-center text-sm text-muted-foreground"
                    >
                        Nothing to show yet.
                    </p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle>Parameters</CardTitle>
                    <CardDescription>
                        Exactly what went to the provider, including the
                        keywords it reads.
                    </CardDescription>
                </CardHeader>

                <CardContent class="space-y-4">
                    <div class="grid gap-1">
                        <h3 class="text-sm font-medium">Prompt</h3>
                        <p class="text-sm break-words whitespace-pre-line">
                            {{ row.prompt }}
                        </p>
                    </div>

                    <dl class="grid grid-cols-2 gap-y-1 text-sm">
                        <dt class="text-muted-foreground">Size</dt>
                        <dd>{{ row.sizeLabel }}</dd>
                        <dt class="text-muted-foreground">Quality</dt>
                        <dd>{{ row.qualityLabel }}</dd>
                    </dl>

                    <div class="grid gap-1">
                        <h3 class="text-sm font-medium">
                            Reference images
                            <span class="text-muted-foreground">
                                ({{ row.referenceImages.length }})</span
                            >
                        </h3>

                        <ul
                            v-if="row.referenceImages.length > 0"
                            class="space-y-1 text-sm"
                        >
                            <li
                                v-for="(url, position) in row.referenceImages"
                                :key="position"
                                class="truncate font-mono text-xs"
                                :title="url"
                            >
                                {{ url }}
                            </li>
                        </ul>

                        <p v-else class="text-sm text-muted-foreground">
                            None - this was drawn from the prompt alone.
                        </p>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Card>
            <CardHeader>
                <CardTitle>Money</CardTitle>
                <CardDescription>
                    The estimate is what was held before the work; the actual is
                    what settled once it finished. Provider costs are exact to
                    nine decimals because that is what the rates are in.
                </CardDescription>
            </CardHeader>

            <CardContent>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead></TableHead>
                            <TableHead class="text-right">
                                Estimated
                            </TableHead>
                            <TableHead class="text-right">Actual</TableHead>
                        </TableRow>
                    </TableHeader>

                    <TableBody>
                        <TableRow>
                            <TableCell class="text-muted-foreground">
                                Provider cost
                            </TableCell>
                            <TableCell class="text-right font-mono text-xs">
                                {{ row.estimated.costUsd ?? '—' }}
                            </TableCell>
                            <TableCell class="text-right font-mono text-xs">
                                {{ row.actual.costUsd ?? '—' }}
                            </TableCell>
                        </TableRow>

                        <TableRow>
                            <TableCell class="text-muted-foreground">
                                Charged to you
                            </TableCell>
                            <TableCell class="text-right tabular-nums">
                                {{ row.estimated.charged ?? '—' }}
                            </TableCell>
                            <TableCell class="text-right tabular-nums">
                                <template v-if="row.actual.charged">
                                    {{ row.actual.charged }}
                                </template>
                                <span
                                    v-else-if="row.estimated.charged"
                                    class="text-muted-foreground"
                                    >{{ row.estimated.charged }} held</span
                                >
                                <span v-else class="text-muted-foreground"
                                    >—</span
                                >
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>

                <p class="mt-3 text-sm text-muted-foreground">
                    The charge is the provider cost plus
                    {{ row.markupPercent }}% markup, rounded up to a cent. The
                    hold was taken against the worst case, so a picture that
                    came in cheap releases the difference back to the balance.
                </p>
            </CardContent>
        </Card>

        <Card
            v-if="row.error.code || row.error.message"
            class="border-destructive/40"
        >
            <CardHeader>
                <CardTitle>The provider refused it</CardTitle>
                <CardDescription>
                    Nothing was changed about the money by this: the row keeps
                    whatever it settled at.
                </CardDescription>
            </CardHeader>

            <CardContent class="space-y-2 text-sm">
                <p v-if="row.error.message">{{ row.error.message }}</p>

                <p v-if="row.error.code">
                    <span class="text-muted-foreground">Code</span>
                    <code class="font-mono text-xs">{{ row.error.code }}</code>
                </p>
            </CardContent>
        </Card>
    </div>
</template>
