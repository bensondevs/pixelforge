<script setup lang="ts">
import type {
    GenerationQualityValue,
    GenerationSizeValue,
    Option,
    PriceEstimate,
    PromptSuggestion,
    QualityDescriptions,
} from '@/types';
import type { FormDataConvertible } from '@inertiajs/core';
import { Form, Head, usePage } from '@inertiajs/vue3';
import { Plus, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import GenerateController from '@/actions/App/Http/Controllers/Generations/GenerateController';
import CostEstimateCard from '@/components/CostEstimateCard.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useReferenceImageCheck } from '@/composables/useReferenceImageCheck';
import { cn } from '@/lib/utils';
import { index as creditsIndex } from '@/routes/credits';

const props = defineProps<{
    sizeOptions: Option<GenerationSizeValue>[];
    qualityOptions: Option<GenerationQualityValue>[];
    qualityDescriptions: QualityDescriptions;
    promptSuggestions: PromptSuggestion[];
    maxReferenceImages: number;
    provider: string;
}>();

const page = usePage();
const credits = computed(() => page.props.credits);

const prompt = ref('');
const size = ref<GenerationSizeValue>(props.sizeOptions[0].value);

// Medium when the enum offers it: the cheapest setting is a poor first picture, and the most
// expensive one is a poor first bill. The list is the server's, so a renamed case falls back to the
// first option rather than to a value this file invented.
const quality = ref<GenerationQualityValue>(
    props.qualityOptions.find((option) => option.value === 'medium')?.value ??
        props.qualityOptions[0].value,
);

const referenceImages = ref<string[]>([]);
const estimate = ref<PriceEstimate | null>(null);

const promptInput = ref<InstanceType<typeof Textarea> | null>(null);

/**
 * A starter is a starting point, not a preset: the sentence goes in whole and the caret follows it, so
 * the next keystroke continues the prompt rather than landing in a field the user has to click back into.
 */
function applySuggestion(suggestion: PromptSuggestion): void {
    prompt.value = suggestion.prompt;
    promptInput.value?.$el?.focus();
}

// Kept out of the template on purpose: a component attribute whose literal text contains `//` makes
// vue-tsc drop the rest of the line it generates for it, which in a scoped slot takes the `v-for` and
// slot bindings down with it. The string is the same, the check is honest again.
const referencePlaceholder = 'https://example.com/reference.png';

/**
 * The rows that actually say something, which is what the estimate should be priced from: a spare
 * row the user has not filled in yet is not going to be sent, so it must not change the number.
 */
const pricedImages = computed(() =>
    referenceImages.value.map((url) => url.trim()).filter((url) => url !== ''),
);

/**
 * The same cleaning, but for the submission: the form reads its values off the DOM, so every empty
 * input arrives here - and `reference_images.*` would reject an empty string as a url, turning a
 * spare row into a failed generation.
 */
function dropBlankImageUrls(
    data: Record<string, FormDataConvertible>,
): Record<string, FormDataConvertible> {
    const rows = Array.isArray(data.reference_images)
        ? data.reference_images
        : [];

    return {
        ...data,
        reference_images: rows.filter(
            (row) => typeof row !== 'string' || row.trim() !== '',
        ),
    };
}

function addReferenceImage(): void {
    if (referenceImages.value.length < props.maxReferenceImages) {
        referenceImages.value.push('');
    }
}

function removeReferenceImage(index: number): void {
    referenceImages.value.splice(index, 1);
}

// The hold is the worst case, so that is the number a balance has to clear - not the estimate's
// lower bound, and not the average the picture may finally settle at.
const beyondBalance = computed(
    () =>
        credits.value !== null &&
        estimate.value !== null &&
        estimate.value.maxChargedCents > credits.value.balanceCents,
);

const { verdictFor, imageCheckBlocking } =
    useReferenceImageCheck(referenceImages);

/**
 * One line per reference row: what the check is doing, what it found, or what it refused.
 *
 * A blank row says nothing because a blank row is not a claim about the internet.
 */
function imageLine(index: number): string {
    const url = (referenceImages.value[index] ?? '').trim();

    if (url === '') {
        return '';
    }

    const verdict = verdictFor(url);

    if (verdict === undefined) {
        return 'Checking that url...';
    }

    if (verdict.status === 'ok') {
        return verdict.format === null ? 'An image' : `${verdict.format} image`;
    }

    return verdict.message;
}

function imageRejected(index: number): boolean {
    const verdict = verdictFor((referenceImages.value[index] ?? '').trim());

    return verdict !== undefined && verdict.status !== 'ok';
}
</script>

<template>
    <Head title="Generate" />

    <h1 class="sr-only">Generate an image</h1>

    <div class="grid gap-8 lg:grid-cols-[1fr_20rem]">
        <div class="space-y-6">
            <Heading
                variant="small"
                title="Generate an image"
                :description="`Describe what you want. ${provider} does the drawing; this app prices it and holds the credits.`"
            />

            <Form
                v-bind="GenerateController.store.form()"
                :transform="dropBlankImageUrls"
                v-slot="{ errors, processing }"
                class="space-y-6"
            >
                <div class="grid gap-2">
                    <div class="flex items-baseline justify-between">
                        <Label for="prompt">Prompt</Label>
                        <span class="text-xs text-muted-foreground tabular-nums"
                            >{{ prompt.length }}/4000</span
                        >
                    </div>
                    <Textarea
                        id="prompt"
                        ref="promptInput"
                        v-model="prompt"
                        name="prompt"
                        maxlength="4000"
                        placeholder="A lighthouse on a cliff at dawn, oil painting"
                        required
                    />
                    <InputError :message="errors.prompt" />

                    <!-- Real buttons with `type="button"`: these fill a field, they never submit the form,
                         and the server's prompt rules are the only ones a submission has to pass. -->
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="suggestion in promptSuggestions"
                            :key="suggestion.title"
                            type="button"
                            :class="
                                cn(
                                    'rounded-full border px-3 py-1 text-xs hover:bg-muted',
                                    prompt === suggestion.prompt &&
                                        'border-primary font-medium',
                                )
                            "
                            @click="applySuggestion(suggestion)"
                        >
                            {{ suggestion.title }}
                        </button>
                    </div>
                </div>

                <div class="grid gap-6 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="size">Size</Label>
                        <Select v-model="size" name="size">
                            <SelectTrigger id="size" class="w-full">
                                <SelectValue placeholder="Size" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in sizeOptions"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError :message="errors.size" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="quality">Quality</Label>
                        <Select v-model="quality" name="quality">
                            <SelectTrigger id="quality" class="w-full">
                                <SelectValue placeholder="Quality" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="option in qualityOptions"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <!-- The one sentence that says what the three levels buy, looked up by the value
                             the picker holds so it moves with the selection. -->
                        <p class="text-xs text-muted-foreground">
                            {{ qualityDescriptions[quality] }}
                        </p>
                        <InputError :message="errors.quality" />
                    </div>
                </div>

                <div class="grid gap-2">
                    <div class="flex items-baseline justify-between">
                        <Label>Reference images</Label>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            :disabled="
                                referenceImages.length >= maxReferenceImages
                            "
                            @click="addReferenceImage"
                        >
                            <Plus />
                            Add
                        </Button>
                    </div>

                    <p class="text-sm text-muted-foreground">
                        Up to {{ maxReferenceImages }} images the provider
                        should look at. Optional.
                    </p>

                    <div
                        v-for="(image, index) in referenceImages"
                        :key="index"
                        class="flex items-start gap-2"
                    >
                        <div class="grid flex-1 gap-1">
                            <Input
                                v-model="referenceImages[index]"
                                :name="`reference_images[]`"
                                type="url"
                                :placeholder="referencePlaceholder"
                            />
                            <InputError
                                v-if="errors[`reference_images.${index}`]"
                                :message="errors[`reference_images.${index}`]"
                            />
                            <p
                                v-if="imageLine(index)"
                                :class="
                                    cn(
                                        'text-xs',
                                        imageRejected(index)
                                            ? 'text-destructive'
                                            : 'text-muted-foreground',
                                    )
                                "
                            >
                                {{ imageLine(index) }}
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :aria-label="`Remove reference image ${index + 1}`"
                            @click="removeReferenceImage(index)"
                        >
                            <X />
                        </Button>
                    </div>

                    <InputError :message="errors.reference_images" />
                </div>

                <InputError :message="errors.generation" class="mt-2" />

                <!-- The one server-side rejection this page cannot predict: the balance moved between
                     the last estimate and the submit, so the hold failed. Its own field, because the
                     fix is a top-up rather than a different prompt. -->
                <div v-if="errors.credits" class="space-y-1">
                    <InputError :message="errors.credits" />

                    <p class="text-sm text-muted-foreground">
                        <a
                            :href="creditsIndex.url()"
                            class="underline underline-offset-4"
                            >Add credits</a
                        >
                        and submit again.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-4">
                    <Button
                        type="submit"
                        class="w-full sm:w-auto"
                        :disabled="
                            processing ||
                            estimate === null ||
                            beyondBalance ||
                            imageCheckBlocking
                        "
                    >
                        Generate
                    </Button>

                    <p
                        v-if="estimate === null"
                        class="text-sm text-muted-foreground"
                    >
                        Waiting for a price.
                    </p>
                </div>
            </Form>
        </div>

        <aside class="lg:sticky lg:top-8 lg:self-start">
            <CostEstimateCard
                v-model:estimate="estimate"
                :prompt="prompt"
                :size="size"
                :quality="quality"
                :reference-images="pricedImages"
                :balance="credits"
            />
        </aside>
    </div>
</template>
