import { router } from '@inertiajs/vue3';
import {
    onMounted,
    onUnmounted,
    ref,
    toValue,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import type { GenerationRow } from '@/types';

export type UseGenerationPollingReturn = {
    polling: Readonly<Ref<boolean>>;
    start: () => void;
    stop: () => void;
};

/**
 * Three seconds: long enough that a page of running generations is not hammering the app, short
 * enough that a picture appearing feels like it happened while you were looking.
 */
const DEFAULT_INTERVAL_MS = 3000;

/**
 * Ask the server again, but only while something is actually running.
 *
 * A generation finishes on its own - a queue worker, or the provider's webhook - and nothing pushes
 * that to an open page, so the page asks. It asks as little as it can: one `setTimeout` at a time,
 * re-armed only if a row still reports `inProgress`, which means a history page full of settled rows
 * makes no requests at all and a finished generation stops the loop by itself.
 *
 * `router.reload({ only: [...] })` rather than a full visit, so the layout, the scroll position and
 * every other prop stay where they are and only the rows and the wallet come back.
 */
export function useGenerationPolling(
    rows: MaybeRefOrGetter<GenerationRow[]>,
    options: { only?: string[]; interval?: number } = {},
): UseGenerationPollingReturn {
    const polling = ref(false);
    const interval = options.interval ?? DEFAULT_INTERVAL_MS;
    const only = options.only ?? ['generations', 'credits'];

    let timer: ReturnType<typeof setTimeout> | undefined;

    function pending(): boolean {
        return toValue(rows).some((row) => row.inProgress);
    }

    function schedule(): void {
        timer = setTimeout(() => {
            timer = undefined;

            if (!pending()) {
                polling.value = false;

                return;
            }

            router.reload({ only });
            schedule();
        }, interval);
    }

    function start(): void {
        if (timer !== undefined || !pending()) {
            return;
        }

        polling.value = true;
        schedule();
    }

    function stop(): void {
        if (timer !== undefined) {
            clearTimeout(timer);
            timer = undefined;
        }

        polling.value = false;
    }

    // SSR renders the page with no timers to arm and nothing to poll; the client mounts and starts.
    onMounted(() => {
        if (typeof window === 'undefined') {
            return;
        }

        start();
    });

    // Inertia swaps the page component rather than unloading the app, so an un-armed timer here
    // would keep reloading props into a component that is no longer on screen.
    onUnmounted(stop);

    return { polling, start, stop };
}
