<script setup lang="ts">
type Props = {
    title: string;
    description?: string;
};

/**
 * The shape of "nothing here yet".
 *
 * An empty list is the first screen every account sees, and it is the one page that can answer the
 * question the rest of the app never gets to ask. What the answer is goes in the slot, because the
 * page knows and this component should not.
 */
defineProps<Props>();
</script>

<template>
    <div
        class="flex flex-col items-center justify-center gap-2 rounded-lg border border-dashed px-6 py-16 text-center"
    >
        <h3 class="text-base font-medium">{{ title }}</h3>

        <p v-if="description" class="max-w-prose text-sm text-muted-foreground">
            {{ description }}
        </p>

        <div
            v-if="$slots.default"
            class="mt-3 flex flex-wrap justify-center gap-2"
        >
            <slot />
        </div>
    </div>
</template>
