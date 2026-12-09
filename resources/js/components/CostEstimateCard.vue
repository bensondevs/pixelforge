<script setup lang="ts">
import type {
    CreditBalance,
    EstimateTokenType,
    GenerationQualityValue,
    GenerationSizeValue,
    PriceEstimate,
} from '@/types';
import { useDebounceFn } from '@vueuse/core';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { csrfToken } from '@/lib/csrf';
import { cn } from '@/lib/utils';
import { index as creditsIndex } from '@/routes/credits';
import { estimate } from '@/routes/generations';

const props = defineProps<{
    prompt: string;
    size: GenerationSizeValue;
    quality: GenerationQualityValue;
    referenceImages: string[];
    balance: CreditBalance | null;
}>();

const emit = defineEmits<{
    (e: 'update:estimate', value: PriceEstimate | null): void;
}>();

/**
 * What the four billed token types are called when a person is reading a price, not a spec.
 */
const TOKEN_LABELS: Record<EstimateTokenType, string> = {
    input_text_tokens: 'Prompt text',
    input_image_tokens: 'Reference images',
    output_tokens: 'Image output',
    reasoning_tokens: 'Reasoning',
};

const price = ref<PriceEstimate | null>(null);
const asking = ref(false);
const stale = ref(false);

let controller: AbortController | null = null;

/**
 * Cents as text, for a number the server never sent formatted: what is left after this hold.
 *
 * `CreditFormatter::usd()` is the shape it mirrors - sign outside, two decimals, thousands grouped -
 * because every number the server does send already arrives formatted, and this is the only derived
 * one on the page.
 */
function usd(cents: number): string {
    return new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency: 'USD',
    }).format(cents / 100);
}

async function ask(): Promise<void> {
    if (typeof window === 'undefined') {
        return;
    }

    // A blank prompt is not a price question - it is the server's `required` rule, and asking with it
    // would trade a 422 for a number that means nothing.
    if (props.prompt.trim() === '') {
        price.value = null;
        stale.value = false;
        emit('update:estimate', null);

        return;
    }

    controller?.abort();
    controller = new AbortController();
    asking.value = true;

    try {
        const response = await fetch(estimate.url(), {
            method: 'POST',
            credentials: 'same-origin',
            signal: controller.signal,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({
                prompt: props.prompt,
                size: props.size,
                quality: props.quality,
                reference_images: props.referenceImages,
            }),
        });

        if (!response.ok) {
            // Keep the last numbers on the screen and say they may not match: half-typed url is the
            // common reason, and the fields that caused it are already showing their own error.
            stale.value = true;

            return;
        }

        price.value = (await response.json()) as PriceEstimate;
        stale.value = false;
        emit('update:estimate', price.value);
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') {
            return;
        }

        stale.value = true;
    } finally {
        asking.value = false;
    }
}

const debounce = useDebounceFn(ask, 400);

watch(
    () => [props.prompt, props.size, props.quality, props.referenceImages],
    debounce,
);

onMounted(debounce);

// A fetch that lands after the page is gone would write into a component nobody is looking at.
onUnmounted(() => {
    controller?.abort();
    controller = null;
});

const heldCents = computed(() => price.value?.maxChargedCents ?? 0);

const remainingCents = computed<number | null>(() =>
    price.value === null || props.balance === null
        ? null
        : props.balance.balanceCents - heldCents.value,
);

const remaining = computed(() =>
    remainingCents.value === null ? null : usd(remainingCents.value),
);

// The hold is the worst case, so that is the number a balance has to clear - not the lower bound of
// the estimate and not whatever the picture may finally settle at.
const short = computed(
    () =>
        price.value !== null &&
        props.balance !== null &&
        price.value.maxChargedCents > props.balance.balanceCents,
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>Cost estimate</CardTitle>
            <CardDescription>
                Priced from the provider's live rates. The worst case is what
                gets held; the real charge settles when the image comes back.
            </CardDescription>
        </CardHeader>

        <CardContent class="space-y-4">
            <div v-if="price === null" class="space-y-2">
                <p
                    v-if="prompt.trim() === ''"
                    class="text-sm text-muted-foreground"
                >
                    Write a prompt and this will price it.
                </p>
                <template v-else>
                    <Skeleton class="h-4 w-full" />
                    <Skeleton class="h-4 w-2/3" />
                </template>
            </div>

            <template v-else>
                <dl class="space-y-1.5 text-sm">
                    <div
                        v-for="(line, token) in price.breakdown"
                        :key="token"
                        class="flex items-baseline justify-between gap-4"
                    >
                        <dt class="text-muted-foreground">
                            {{ TOKEN_LABELS[token as EstimateTokenType] }}
                            <span class="tabular-nums"
                                >({{ line.tokens }} tokens)</span
                            >
                        </dt>
                        <dd class="tabular-nums">{{ line.usd }}</dd>
                    </div>
                </dl>

                <div class="space-y-1 border-t pt-3 text-sm">
                    <div class="flex items-baseline justify-between gap-4">
                        <dt class="text-muted-foreground">Estimated charge</dt>
                        <dd class="font-medium tabular-nums">
                            {{ price.minCharged }}&ndash;{{ price.charged }}
                        </dd>
                    </div>
                    <div class="flex items-baseline justify-between gap-4">
                        <dt class="text-muted-foreground">
                            Held until it finishes
                        </dt>
                        <!-- `maxChargedCents` is the same number as `chargedCents`: both are the worst
                             case rounded up, which is the point of the hold. -->
                        <dd class="tabular-nums">{{ price.charged }}</dd>
                    </div>
                    <div
                        v-if="remaining !== null"
                        class="flex items-baseline justify-between gap-4"
                    >
                        <dt class="text-muted-foreground">
                            Balance after this
                        </dt>
                        <dd
                            :class="
                                cn(
                                    'tabular-nums',
                                    (remainingCents ?? 0) < 0 &&
                                        'text-destructive',
                                )
                            "
                        >
                            {{ remaining }}
                        </dd>
                    </div>
                </div>

                <p v-if="short" class="text-sm text-destructive">
                    This holds {{ price.charged }} and your balance is
                    {{ balance?.formatted }}.
                    <a
                        :href="creditsIndex.url()"
                        class="underline underline-offset-4"
                    >
                        Add credits
                    </a>
                </p>
            </template>

            <p v-if="stale" class="text-xs text-muted-foreground">
                Still showing the last price that worked - fix what the form is
                complaining about.
            </p>
        </CardContent>
    </Card>
</template>
