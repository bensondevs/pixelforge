<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import CreditController from '@/actions/App/Http/Controllers/Credits/CreditController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { usd } from '@/lib/money';

defineProps<{ presets: number[] }>();

/**
 * The same band `PurchaseCreditsRequest` enforces, written here in cents and shown in dollars.
 *
 * Two units because two audiences: the field the server reads is a whole number of cents, while the
 * box a person types in is dollars - and a cents input that let someone type `1000000` would be a
 * validation error away from the same outcome the `min`/`max` here exist to prevent.
 */
const MINIMUM_CENTS = 100;
const MAXIMUM_CENTS = 100_000;

const dollars = ref((MINIMUM_CENTS / 100).toFixed(2));

const amountCents = computed<number | ''>(() => {
    const typed = Number(dollars.value);

    return dollars.value.trim() === '' || !Number.isFinite(typed)
        ? ''
        : Math.round(typed * 100);
});

function choose(cents: number): void {
    dollars.value = (cents / 100).toFixed(2);
}
</script>

<template>
    <Dialog>
        <DialogTrigger as-child>
            <Button variant="secondary">Add credits</Button>
        </DialogTrigger>

        <DialogContent>
            <Form
                v-bind="CreditController.store.form()"
                :options="{ preserveScroll: true }"
                class="space-y-6"
                v-slot="{ errors, processing, reset, clearErrors }"
            >
                <DialogHeader class="space-y-3">
                    <DialogTitle>Add credits</DialogTitle>
                    <DialogDescription>
                        There is no payment provider in this build: confirming
                        mints the credits onto the balance immediately, which is
                        why the amount is checked before it gets here.
                    </DialogDescription>
                </DialogHeader>

                <div class="grid gap-2">
                    <Label for="amount">Amount</Label>

                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-for="cents in presets"
                            :key="cents"
                            type="button"
                            variant="outline"
                            size="sm"
                            :class="
                                cn(
                                    'tabular-nums',
                                    amountCents === cents &&
                                        'border-primary text-primary',
                                )
                            "
                            @click="choose(cents)"
                        >
                            {{ usd(cents) }}
                        </Button>
                    </div>

                    <Input
                        id="amount"
                        v-model="dollars"
                        type="number"
                        inputmode="decimal"
                        step="0.01"
                        :min="MINIMUM_CENTS / 100"
                        :max="MAXIMUM_CENTS / 100"
                        required
                    />

                    <!-- The field the request reads. Nothing in the dialog sends dollars, so the
                         rounding to whole cents happens exactly once, here. -->
                    <input
                        type="hidden"
                        name="amount_cents"
                        :value="amountCents"
                    />

                    <p class="text-xs text-muted-foreground tabular-nums">
                        {{ usd(MINIMUM_CENTS) }} to {{ usd(MAXIMUM_CENTS) }}.
                    </p>

                    <InputError :message="errors.amount_cents" />
                </div>

                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button
                            variant="secondary"
                            @click="
                                () => {
                                    clearErrors();
                                    reset();
                                }
                            "
                        >
                            Cancel
                        </Button>
                    </DialogClose>

                    <Button type="submit" :disabled="processing">
                        Add {{ amountCents === '' ? '' : usd(amountCents) }}
                    </Button>
                </DialogFooter>
            </Form>
        </DialogContent>
    </Dialog>
</template>
