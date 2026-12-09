<script setup lang="ts">
import type {
    GenerationPaginator,
    GenerationRow,
    GenerationStatusValue,
    Option,
} from '@/types';
import { Form, Head, Link, router, usePage } from '@inertiajs/vue3';
import { RefreshCw } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import GenerationController from '@/actions/App/Http/Controllers/Generations/GenerationController';
import EmptyState from '@/components/EmptyState.vue';
import GenerationStatusBadge from '@/components/GenerationStatusBadge.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useGenerationPolling } from '@/composables/useGenerationPolling';
import { usd } from '@/lib/money';
import { index as creditsIndex } from '@/routes/credits';
import {
    create as generatePage,
    index as generationsIndex,
    show,
} from '@/routes/generations';

const props = defineProps<{
    generations: GenerationPaginator;
    chargedCents: number;
    statusOptions: Option<GenerationStatusValue>[];
    status: GenerationStatusValue | null;
}>();

/**
 * reka-ui needs a real string for "no filter", so the select gets a value of its own rather than an
 * empty one - and the sentinel never reaches the url, which stays exactly as `?status=` made it.
 */
const ALL = 'all';

const statusFilter = ref<string>(props.status ?? ALL);
const rows = computed<GenerationRow[]>(() => props.generations.data);
const page = usePage();
const pageErrors = computed(() => page.props.errors);

// `chargedCents` is in the reload list because the server recomputes it from the same query the rows
// came out of: polling the rows alone would leave the total behind and read like a billing error.
const { polling } = useGenerationPolling(rows, {
    only: ['generations', 'chargedCents'],
});

watch(statusFilter, (value) => {
    if (value === props.status || (value === ALL && props.status === null)) {
        return;
    }

    router.get(
        value === ALL
            ? generationsIndex.url()
            : generationsIndex.url({ query: { status: value } }),
        {
            only: ['generations', 'chargedCents', 'status'],
            preserveScroll: true,
        },
    );
});
</script>

<template>
    <Head title="History" />

    <h1 class="sr-only">Generation history</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="History"
            description="Every picture this account asked for, newest first, with what it cost."
        />

        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="grid gap-2">
                <label class="text-sm text-muted-foreground" for="status">
                    Status
                </label>
                <Select id="status" v-model="statusFilter">
                    <SelectTrigger class="w-44">
                        <SelectValue placeholder="Any status" />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem :value="ALL">Any</SelectItem>
                        <SelectItem
                            v-for="option in statusOptions"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <p class="text-sm text-muted-foreground">
                Charged in this view
                <span class="font-medium text-foreground tabular-nums">{{
                    usd(chargedCents)
                }}</span>
            </p>
        </div>

        <InputError :message="pageErrors.generation" />

        <!-- A retry is priced at today's rates, so a row that was affordable when it ran may not be
             affordable now. Its own field, because the way out is a top-up rather than a different
             picture - the same split the generate form makes. -->
        <div v-if="pageErrors.credits" class="space-y-1">
            <InputError :message="pageErrors.credits" />

            <p class="text-sm text-muted-foreground">
                <a
                    :href="creditsIndex.url()"
                    class="underline underline-offset-4"
                    >Add credits</a
                >
                and retry.
            </p>
        </div>

        <p v-if="polling" class="text-sm text-muted-foreground">
            Updating while a generation is still running.
        </p>

        <Table v-if="rows.length > 0">
            <TableHeader>
                <TableRow>
                    <TableHead>Picture</TableHead>
                    <TableHead>Prompt</TableHead>
                    <TableHead>Settings</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead class="text-right">Estimated</TableHead>
                    <TableHead class="text-right">Charged</TableHead>
                    <TableHead class="text-right">
                        <span class="sr-only">Actions</span>
                    </TableHead>
                </TableRow>
            </TableHeader>

            <TableBody>
                <TableRow v-for="row in rows" :key="row.uuid">
                    <TableCell>
                        <div class="flex items-center gap-2">
                            <img
                                v-if="row.image.url"
                                :src="row.image.url"
                                :alt="`Image for: ${row.prompt}`"
                                class="size-12 rounded-md border object-cover"
                                loading="lazy"
                            />
                            <div
                                v-else
                                class="flex size-12 items-center justify-center rounded-md border border-dashed bg-muted text-xs text-muted-foreground"
                            >
                                {{ row.inProgress ? '···' : '—' }}
                            </div>
                            <span
                                v-if="row.image.expired"
                                class="text-xs text-muted-foreground"
                                >expired at provider</span
                            >
                        </div>
                    </TableCell>

                    <TableCell class="max-w-md">
                        <Link
                            :href="show(row)"
                            class="line-clamp-2 underline-offset-4 hover:underline"
                            :title="row.prompt"
                            >{{ row.prompt }}</Link
                        >
                    </TableCell>

                    <TableCell
                        class="text-sm whitespace-nowrap text-muted-foreground"
                    >
                        {{ row.sizeLabel }} · {{ row.qualityLabel }}
                    </TableCell>

                    <TableCell>
                        <GenerationStatusBadge
                            :status="row.status"
                            :label="row.statusLabel"
                        />
                    </TableCell>

                    <TableCell class="text-right tabular-nums">
                        {{ row.estimated.charged ?? '—' }}
                    </TableCell>

                    <!-- An unsettled row is not free: the estimate is what is sitting in the hold, so
                         that is the number shown, labelled for what it is. -->
                    <TableCell class="text-right tabular-nums">
                        <template v-if="row.actual.charged">
                            {{ row.actual.charged }}
                        </template>
                        <span
                            v-else-if="row.estimated.charged"
                            class="text-muted-foreground"
                            >{{ row.estimated.charged }} held</span
                        >
                        <span v-else class="text-muted-foreground">—</span>
                    </TableCell>

                    <TableCell class="text-right">
                        <Form
                            v-if="!row.inProgress"
                            v-bind="GenerationController.retry.form(row)"
                            v-slot="{ processing: retrying }"
                        >
                            <Button
                                type="submit"
                                variant="ghost"
                                size="sm"
                                :disabled="retrying"
                            >
                                <RefreshCw />
                                Retry
                            </Button>
                        </Form>
                        <span v-else class="text-xs text-muted-foreground"
                            >running</span
                        >
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>

        <EmptyState
            v-else-if="status === null"
            title="No generations yet"
            description="Every picture you ask for lands here with what it cost. The provider also reads four keywords in a prompt, which is the honest way to see a failure or a slow one on purpose:"
        >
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
            <Button as-child size="sm" class="ml-2">
                <Link :href="generatePage()">Generate something</Link>
            </Button>
        </EmptyState>

        <EmptyState
            v-else
            :title="`Nothing ${status}`"
            description="No generation of this account carries that status. Clear the filter to see the whole history."
        >
            <Button as-child variant="outline" size="sm">
                <Link :href="generationsIndex.url()">Show all</Link>
            </Button>
        </EmptyState>

        <div
            v-if="generations.meta.total > 0"
            class="flex flex-wrap items-center justify-between gap-4 text-sm text-muted-foreground"
        >
            <p class="tabular-nums">
                {{ generations.meta.from }}–{{ generations.meta.to }} of
                {{ generations.meta.total }}
            </p>

            <div class="flex items-center gap-4">
                <Link
                    v-if="generations.links.prev"
                    :href="generations.links.prev"
                    class="underline underline-offset-4"
                    >Newer</Link
                >
                <span class="tabular-nums">
                    Page {{ generations.meta.currentPage }} of
                    {{ generations.meta.lastPage }}
                </span>
                <Link
                    v-if="generations.links.next"
                    :href="generations.links.next"
                    class="underline underline-offset-4"
                    >Older</Link
                >
            </div>
        </div>
    </div>
</template>
