import { useDebounceFn } from '@vueuse/core';
import { computed, onUnmounted, ref, toValue, watch } from 'vue';
import type { MaybeRefOrGetter, Ref } from 'vue';
import type { ReferenceImageVerdict } from '@/types';
import { csrfToken } from '@/lib/csrf';
import { inspect as inspectImage } from '@/routes/generations';

export type UseReferenceImageCheckReturn = {
    verdicts: Readonly<Ref<Record<string, ReferenceImageVerdict>>>;
    verdictFor: (url: string) => ReferenceImageVerdict | undefined;
    checking: Readonly<Ref<boolean>>;
    rejected: Readonly<Ref<boolean>>;
    imageCheckBlocking: Readonly<Ref<boolean>>;
    probe: (url: string) => Promise<void>;
};

/**
 * Long enough that typing a url is one check rather than thirty, short enough that a paste feels instant.
 */
const DEBOUNCE_MS = 600;

/**
 * The address is its own key, trimmed the way the form sends it.
 */
function key(url: string): string {
    return url.trim();
}

/**
 * A check that never came back is still a check that did not pass.
 *
 * The verdict says `unreachable` rather than inventing a fifth status: from where the button sits, an
 * address this app could not ask about is exactly as unproven as one that answered with a web page. The
 * server's own sentence is kept when it sent one, because a 422 here means the address is malformed and
 * that is worth reading.
 */
function couldNotCheck(url: string, body: unknown): ReferenceImageVerdict {
    const message =
        typeof body === 'object' &&
        body !== null &&
        'message' in body &&
        typeof body.message === 'string' &&
        body.message !== ''
            ? body.message
            : 'This app could not check that address.';

    return {
        url,
        status: 'unreachable',
        format: null,
        contentType: null,
        message,
    };
}

/**
 * Ask the server, while the person is still typing, whether each reference url really serves a picture.
 *
 * Nothing here waits on a push: one fetch per address, awaited, and the answer is rendered. A generation
 * takes a minute and the user has left the page by then; an image check takes a few hundred milliseconds
 * and belongs in the same breath as the paste that caused it.
 *
 * A watcher over the whole list is what makes pasting count as well as typing - both move `v-model`, and
 * a listener on `input` would have missed the one that arrives as a context-menu action.
 */
export function useReferenceImageCheck(
    input: MaybeRefOrGetter<string[]>,
): UseReferenceImageCheckReturn {
    const verdicts = ref<Record<string, ReferenceImageVerdict>>({});

    const inFlight = new Set<string>();
    const controllers = new Map<string, AbortController>();

    function addresses(): string[] {
        return toValue(input)
            .map(key)
            .filter((url) => url !== '');
    }

    function verdictFor(url: string): ReferenceImageVerdict | undefined {
        return url.trim() === '' ? undefined : verdicts.value[key(url)];
    }

    async function probe(url: string): Promise<void> {
        const address = key(url);

        if (
            address === '' ||
            verdicts.value[address] !== undefined ||
            inFlight.has(address)
        ) {
            return;
        }

        // SSR has no fetch to make and no document to read a csrf token from.
        if (typeof window === 'undefined') {
            return;
        }

        inFlight.add(address);
        controllers.get(address)?.abort();

        const controller = new AbortController();
        controllers.set(address, controller);

        try {
            const response = await fetch(inspectImage.url(), {
                method: 'POST',
                credentials: 'same-origin',
                signal: controller.signal,
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({ url: address }),
            });

            verdicts.value[address] = response.ok
                ? ((await response.json()) as ReferenceImageVerdict)
                : couldNotCheck(
                      address,
                      await response.json().catch(() => null),
                  );
        } catch (error) {
            if (error instanceof DOMException && error.name === 'AbortError') {
                return;
            }

            verdicts.value[address] = couldNotCheck(address, null);
        } finally {
            inFlight.delete(address);
        }
    }

    const check = useDebounceFn(() => {
        for (const address of addresses()) {
            void probe(address);
        }
    }, DEBOUNCE_MS);

    watch(
        addresses,
        (present) => {
            // A row that was removed has to stop counting: its verdict would keep the button disabled
            // forever, and its request would land in a form nobody is looking at.
            for (const address of Object.keys(verdicts.value)) {
                if (!present.includes(address)) {
                    delete verdicts.value[address];
                }
            }

            for (const [address, controller] of controllers) {
                if (!present.includes(address)) {
                    controller.abort();
                    controllers.delete(address);
                    inFlight.delete(address);
                }
            }

            void check();
        },
        { flush: 'post' },
    );

    /** A typed address with no verdict yet is still being decided, and the debounce is part of that. */
    const checking = computed(() =>
        addresses().some((address) => verdicts.value[address] === undefined),
    );

    const rejected = computed(() =>
        addresses().some((address) => {
            const verdict = verdicts.value[address];

            return verdict !== undefined && verdict.status !== 'ok';
        }),
    );

    const imageCheckBlocking = computed(() => checking.value || rejected.value);

    // Inertia swaps the page component rather than unloading the app, so an unfinished check would write
    // into a form that is already gone.
    onUnmounted(() => {
        for (const controller of controllers.values()) {
            controller.abort();
        }

        controllers.clear();
        inFlight.clear();
    });

    return {
        verdicts,
        verdictFor,
        checking,
        rejected,
        imageCheckBlocking,
        probe,
    };
}
