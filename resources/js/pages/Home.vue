<script setup lang="ts">
import type { HomeFacts } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { BadgeCheck, CircleAlert, ExternalLink } from '@lucide/vue';
import { usd } from '@/lib/money';
import { report as adminReport } from '@/routes/admin';
import { index as credits } from '@/routes/credits';
import { create as generate, index as generations } from '@/routes/generations';
import { dashboard, login, register } from '@/routes';

defineProps<{
    facts: HomeFacts;
}>();

/**
 * The provider's rate keys, spelled the way a person reads them.
 *
 * Only the four keys `config/ai.php` documents are named, so an unrecognised key from a refreshed table
 * still renders - as its own snake-case label rather than disappearing from a page whose whole job is to
 * show what pricing costs.
 */
const RATE_LABELS: Record<string, string> = {
    input_text_tokens: 'Input · text tokens',
    input_image_tokens: 'Input · image tokens',
    output_tokens: 'Output tokens',
    reasoning_tokens: 'Reasoning tokens',
};

function rateLabel(key: string): string {
    return RATE_LABELS[key] ?? key.replace(/_/g, ' ');
}
</script>

<template>
    <Head title="Reviewer handbook" />

    <div
        class="relative min-h-screen overflow-x-hidden bg-background text-foreground"
    >
        <div
            class="pointer-events-none absolute inset-x-0 top-0 h-96 bg-[radial-gradient(60rem_32rem_at_20%_-6rem,color-mix(in_oklch,var(--primary)_7%,transparent),transparent)]"
        ></div>

        <div class="relative mx-auto w-full max-w-5xl px-6 pb-20 lg:px-10">
            <header
                class="flex flex-wrap items-center justify-between gap-4 border-b border-border py-6"
            >
                <p
                    class="text-sm leading-none font-semibold tracking-tight text-muted-foreground"
                >
                    PromptEdit · take-home build
                </p>
                <nav class="flex items-center gap-2 text-sm">
                    <a
                        href="https://github.com/bensondevs/pixelforge"
                        target="_blank"
                        rel="noreferrer"
                        class="rounded-md px-3 py-1.5 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
                    >
                        Source
                    </a>
                    <a
                        href="https://pixelforge.promptedit.dev/docs"
                        target="_blank"
                        rel="noreferrer"
                        class="rounded-md px-3 py-1.5 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
                    >
                        API docs
                    </a>
                    <Link
                        v-if="$page.props.auth.user"
                        :href="dashboard()"
                        class="rounded-md bg-primary px-3 py-1.5 font-medium text-primary-foreground transition-opacity hover:opacity-90"
                    >
                        Dashboard
                    </Link>
                    <template v-else>
                        <Link
                            :href="login()"
                            class="rounded-md px-3 py-1.5 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
                        >
                            Log in
                        </Link>
                        <Link
                            :href="register()"
                            class="rounded-md bg-primary px-3 py-1.5 font-medium text-primary-foreground transition-opacity hover:opacity-90"
                        >
                            Register
                        </Link>
                    </template>
                </nav>
            </header>

            <section class="grid gap-8 py-16 lg:grid-cols-[1fr_18rem] lg:py-20">
                <div
                    class="space-y-5 transition-opacity duration-700 starting:opacity-0"
                >
                    <p
                        class="text-xs font-medium tracking-[0.18em] text-primary uppercase"
                    >
                        Senior Product Engineer assessment
                    </p>
                    <h1
                        class="max-w-2xl text-3xl leading-[1.1] font-semibold tracking-tight text-balance sm:text-4xl"
                    >
                        Everything needed to check the numbers, on one page.
                    </h1>
                    <p
                        class="max-w-2xl text-[15px] leading-7 text-muted-foreground"
                    >
                        A Laravel 13, Inertia and Vue 3 application that
                        generates images through the fictional Pixelforge API,
                        prices each one from its token usage, and charges the
                        user for it. What follows is the short version of the
                        codebase: where each requirement of the brief lives, how
                        to run the checks that cover it, and how to make the
                        provider misbehave on purpose so the money can be
                        watched while it does.
                    </p>
                    <p
                        class="max-w-2xl text-[15px] leading-7 text-muted-foreground"
                    >
                        The source is public at
                        <a
                            href="https://github.com/bensondevs/pixelforge"
                            target="_blank"
                            rel="noreferrer"
                            class="font-medium text-foreground underline underline-offset-4"
                            >github.com/bensondevs/pixelforge</a
                        >, and the history is one commit per reviewable step.
                    </p>
                </div>

                <aside
                    class="grid h-fit gap-3 self-start rounded-lg border border-border bg-card p-5 text-sm transition-opacity delay-150 duration-700 starting:opacity-0"
                >
                    <p
                        class="text-xs font-medium tracking-[0.14em] text-muted-foreground uppercase"
                    >
                        Start here
                    </p>

                    <template v-if="$page.props.auth.user">
                        <Link
                            :href="generate()"
                            class="flex items-center justify-between gap-3 rounded-md bg-primary px-3 py-2 font-medium text-primary-foreground transition-opacity hover:opacity-90"
                        >
                            Generate an image
                            <ExternalLink class="size-4" />
                        </Link>
                        <Link
                            :href="generations()"
                            class="rounded-md border border-border px-3 py-2 transition-colors hover:bg-accent"
                            >Generation history</Link
                        >
                        <Link
                            :href="credits()"
                            class="rounded-md border border-border px-3 py-2 transition-colors hover:bg-accent"
                            >Credits and ledger</Link
                        >
                        <Link
                            v-if="$page.props.auth.user.is_admin"
                            :href="adminReport()"
                            class="rounded-md border border-border px-3 py-2 transition-colors hover:bg-accent"
                            >Admin spend report</Link
                        >
                    </template>
                    <template v-else>
                        <Link
                            :href="register()"
                            class="flex items-center justify-between gap-3 rounded-md bg-primary px-3 py-2 font-medium text-primary-foreground transition-opacity hover:opacity-90"
                        >
                            Make an account
                            <ExternalLink class="size-4" />
                        </Link>
                        <Link
                            :href="login()"
                            class="rounded-md border border-border px-3 py-2 transition-colors hover:bg-accent"
                            >Log in instead</Link
                        >
                    </template>

                    <a
                        href="https://pixelforge.promptedit.dev/assessment"
                        target="_blank"
                        rel="noreferrer"
                        class="rounded-md border border-border px-3 py-2 transition-colors hover:bg-accent"
                        >The brief this answers</a
                    >
                </aside>
            </section>

            <section class="space-y-6">
                <div class="flex items-baseline gap-4">
                    <span
                        class="font-mono text-xs leading-none text-muted-foreground tabular-nums"
                        >01</span
                    >
                    <h2 class="text-xl font-semibold tracking-tight">
                        This installation
                    </h2>
                </div>
                <p
                    class="max-w-3xl text-[15px] leading-7 text-muted-foreground"
                >
                    Read live from the configuration the running app uses,
                    rather than typed into the page, so what is written here is
                    what the box actually does - including the webhook endpoint
                    to point the provider at.
                </p>

                <dl class="grid gap-x-8 gap-y-5 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Provider
                        </dt>
                        <dd class="mt-1 font-mono text-sm">
                            {{ facts.provider }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Model
                        </dt>
                        <dd class="mt-1 font-mono text-sm">
                            {{ facts.model }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Base URL
                        </dt>
                        <dd class="mt-1 font-mono text-sm break-all">
                            {{ facts.baseUrl }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            API key
                        </dt>
                        <dd class="mt-1">
                            <Badge
                                :variant="
                                    facts.apiKeyConfigured
                                        ? 'default'
                                        : 'secondary'
                                "
                                class="gap-1 font-normal"
                            >
                                <BadgeCheck
                                    v-if="facts.apiKeyConfigured"
                                    class="size-3.5"
                                />
                                <CircleAlert v-else class="size-3.5" />
                                {{
                                    facts.apiKeyConfigured
                                        ? 'configured'
                                        : 'missing'
                                }}
                            </Badge>
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Webhook secret
                        </dt>
                        <dd class="mt-1">
                            <Badge
                                :variant="
                                    facts.webhookSecretConfigured
                                        ? 'default'
                                        : 'secondary'
                                "
                                class="gap-1 font-normal"
                            >
                                <BadgeCheck
                                    v-if="facts.webhookSecretConfigured"
                                    class="size-3.5"
                                />
                                <CircleAlert v-else class="size-3.5" />
                                {{
                                    facts.webhookSecretConfigured
                                        ? 'configured'
                                        : 'missing'
                                }}
                            </Badge>
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Pricing table
                        </dt>
                        <dd class="mt-1">
                            <Badge
                                :variant="
                                    facts.pricingCached
                                        ? 'default'
                                        : 'secondary'
                                "
                                class="gap-1 font-normal"
                            >
                                <BadgeCheck
                                    v-if="facts.pricingCached"
                                    class="size-3.5"
                                />
                                <CircleAlert v-else class="size-3.5" />
                                {{
                                    facts.pricingCached
                                        ? 'refreshed from provider'
                                        : 'config fallback'
                                }}
                            </Badge>
                        </dd>
                    </div>
                </dl>

                <div class="rounded-lg border border-border bg-card p-5">
                    <p
                        class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                    >
                        Webhook endpoint
                    </p>
                    <p class="mt-2 font-mono text-sm break-all">
                        POST {{ facts.webhookUrl }}
                    </p>
                    <p class="mt-3 text-sm leading-6 text-muted-foreground">
                        Put that in the Pixelforge dashboard beside the key this
                        install uses. A delivery older than
                        <span class="tabular-nums">{{
                            facts.webhookToleranceSeconds
                        }}</span>
                        seconds against its own signature timestamp is rejected,
                        which is what bounds a replay while still letting a
                        retry that queued behind an outage land.
                    </p>
                </div>

                <dl class="grid gap-x-8 gap-y-5 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Markup
                        </dt>
                        <dd class="mt-1 text-sm font-medium tabular-nums">
                            {{ facts.markupPercent }}% over cost, rounded
                            {{ facts.chargeRounding }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Credits are
                        </dt>
                        <dd class="mt-1 text-sm font-medium">
                            US dollars, in {{ facts.creditUnit }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            New account starts with
                        </dt>
                        <dd class="mt-1 text-sm font-medium tabular-nums">
                            {{ usd(facts.signupCreditsCents) }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Low-balance warning below
                        </dt>
                        <dd class="mt-1 text-sm font-medium tabular-nums">
                            {{ usd(facts.lowBalanceCents) }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Queue connection
                        </dt>
                        <dd class="mt-1 font-mono text-sm">
                            {{ facts.queueConnection }}
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Stale after
                        </dt>
                        <dd class="mt-1 text-sm font-medium tabular-nums">
                            {{ facts.staleAfterSeconds }}s
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Synchronous wait
                        </dt>
                        <dd class="mt-1 text-sm font-medium tabular-nums">
                            {{ facts.waitTimeoutSeconds }}s, polling every
                            {{ facts.pollIntervalSeconds }}s
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Reference images
                        </dt>
                        <dd class="mt-1 text-sm font-medium tabular-nums">
                            up to {{ facts.maxReferenceImages }} per generation
                        </dd>
                    </div>
                    <div>
                        <dt
                            class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            Environment
                        </dt>
                        <dd class="mt-1 font-mono text-sm">
                            {{ facts.environment }}
                        </dd>
                    </div>
                </dl>

                <div class="overflow-hidden rounded-lg border border-border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted/50">
                            <tr>
                                <th class="px-5 py-2.5 text-left font-medium">
                                    Published rate
                                </th>
                                <th
                                    class="px-5 py-2.5 text-right font-medium tabular-nums"
                                >
                                    USD per 1M tokens
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="(rate, key) in facts.pricingRates"
                                :key="key"
                                class="border-t border-border"
                            >
                                <td class="px-5 py-2.5 text-muted-foreground">
                                    {{ rateLabel(String(key)) }}
                                </td>
                                <td
                                    class="px-5 py-2.5 text-right font-mono tabular-nums"
                                >
                                    ${{ rate }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-sm leading-6 text-muted-foreground">
                    These are the numbers every estimate and every settled
                    charge is computed from - integer arithmetic in nanodollars,
                    never a float. The token tables they are applied to,
                    including the 765 input tokens a reference image bills and
                    the reasoning bands that only resolve at the end, live in
                    <code
                        class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs"
                        >app-modules/finance/config/finance.php</code
                    >.
                </p>
            </section>
        </div>
    </div>
</template>
