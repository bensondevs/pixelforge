<script setup lang="ts">
import type { HomeFacts } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { BadgeCheck, CircleAlert, ExternalLink } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import { usd } from '@/lib/money';
import { report as adminReport } from '@/routes/admin';
import { index as credits } from '@/routes/credits';
import { create as generate, index as generations } from '@/routes/generations';
import { dashboard, login, register } from '@/routes';

defineProps<{
    facts: HomeFacts;
}>();

/**
 * The public repository, because almost every claim on this page is a file a reader can open.
 *
 * Paths are written the way they read in an editor - `app-modules/finance/src/...` - and turned into a
 * GitHub URL here rather than sixty times in the markup, so host and branch live in one constant. A final
 * segment with an extension is a file and gets `blob`; without one it is a directory and gets `tree`.
 */
const REPO = 'https://github.com/bensondevs/pixelforge';

function sourceUrl(path: string): string {
    const kind = path.split('/').at(-1)?.includes('.') ? 'blob' : 'tree';

    return `${REPO}/${kind}/main/${path}`;
}

/**
 * The provider's rate keys, spelled the way a person reads them.
 *
 * Only the four keys the `GET /v1/pricing` payload names are given a sentence, so a key added to a future
 * table still renders - as its own snake-case label rather than vanishing from a page whose job is to show
 * what each token costs.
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

/**
 * One line of the brief, answered with the files that answer it and the step that proves it.
 *
 * The paths are written out rather than summarised on purpose: the fastest way to check a claim about this
 * codebase is to open the file it points at.
 */
type Requirement = {
    title: string;
    ask: string;
    where: string[];
    prove: string[];
    stretch?: boolean;
};

const REQUIREMENTS: Requirement[] = [
    {
        title: 'Generating',
        ask: 'A prompt, a size, a quality and optional reference image URLs, with what it will cost shown before anything is submitted.',
        where: [
            'routes/generations.php',
            'app/Http/Controllers/Generations/GenerateController.php',
            'app/Http/Controllers/Generations/EstimateController.php',
            'app/Http/Controllers/Generations/InspectReferenceImageController.php',
            'app/Concerns/GenerationValidationRules.php',
            'app/Support/ReferenceImageInspector.php',
            'resources/js/pages/generate/Create.vue',
            'resources/js/components/CostEstimateCard.vue',
        ],
        prove: [
            'Open /generate and move the size, the quality or the prompt: the figure recomputes against POST /generate/estimate, and nothing is submitted, held or billed while you do it.',
            'Reference URLs are fetched server-side and proved to be images before they are priced, because a reference image bills 765 tokens and an unpiced one is a charge nobody quoted.',
            'The estimate and the submission run through the same pricing path, so the number shown is the number the hold takes.',
        ],
    },
    {
        title: 'Pricing',
        ask: "Pixelforge's cost plus a 25% markup, part of the cost only knowable once the generation finishes. Failures cost nothing.",
        where: [
            'app-modules/finance/config/finance.php',
            'app-modules/finance/src/Support/Money/NanoMoney.php',
            'app-modules/finance/src/Support/Pricing/TokenPricer.php',
            'app-modules/finance/src/Support/Pricing/PriceEstimator.php',
            'app-modules/generations/src/Actions/SubmitGeneration.php',
            'app-modules/generations/src/Actions/SettleGenerationCost.php',
            'app-modules/generations/src/Observers/SettleTerminalGeneration.php',
        ],
        prove: [
            'generations carries both sides of the promise side by side: estimated_provider_cost_nanodollars and estimated_charged_cents against provider_cost_nanodollars and charged_cents.',
            'A finished row is priced from the token usage the provider reported and the rates that were snapshotted onto it when it was submitted - never from today\'s price list.',
            'A failed row is released, not captured: hold_released_at is written, no capture is, and the balance comes back whole.',
            'Rounding goes up to whole cents at the moment a user is charged, and only there; everything before it stays an integer count of nanodollars.',
        ],
    },
    {
        title: 'History',
        ask: 'Live status, the estimated and the actual cost, and the image.',
        where: [
            'app-modules/generations/src/Models/Generation.php',
            'app-modules/generations/src/Scopes/InProgress.php',
            'app-modules/generations/src/Scopes/Terminal.php',
            'app-modules/generations/src/Support/UserGenerationQuery.php',
            'app-modules/generations/src/DataTransferObjects/GenerationPresenter.php',
            'resources/js/pages/generations/Index.vue',
            'resources/js/composables/useGenerationPolling.ts',
        ],
        prove: [
            'A row you are looking at moves queued → in progress → succeeded or failed without a reload, and the polling stops once the row is terminal.',
            'Each generation\'s own copy of the picture is stored on the public disk, because Pixelforge\'s URL expires about a day after it finishes.',
            'Ownership is filtered in one query class that the dashboard, the history list and the detail page all read, so three screens cannot describe three sets of rows.',
        ],
    },
    {
        title: 'Webhooks',
        ask: 'Receive them, verify the signature, and reach the right state when events arrive twice or out of order.',
        where: [
            'routes/webhooks.php',
            'app-modules/generations/src/Http/Controllers/PixelforgeWebhookController.php',
            'app-modules/generations/src/Http/Middleware/RecordPixelforgeWebhook.php',
            'app-modules/generations/src/Actions/Webhooks/ApplyWebhookEvent.php',
            'app-modules/generations/src/Models/GenerationWebhookEvent.php',
            'app-modules/generations/src/Jobs/ResolveUnknownGenerationEvent.php',
            'app-modules/pixelforge/src/Support/SignatureVerifier.php',
        ],
        prove: [
            'Resend the same event twice from the Pixelforge dashboard. generation_webhook_events.event_id is unique in the schema, so the second delivery is recorded as a duplicate and settles nothing again.',
            'Send them out of order. A row that already carries settled_at is left alone, and the row is re-read under a lock, because the same finish can arrive from the wait loop, a webhook and the stale sweep at once.',
            'An event naming a generation this database has never seen is not dropped: it is stored, and a queued job asks the provider whose it is.',
        ],
    },
    {
        title: 'Admin report',
        stretch: true,
        ask: 'Credit spend, provider cost and profit per day and per user, matching what GET /v1/usage reports.',
        where: [
            'routes/admin.php',
            'app/Http/Controllers/Admin/SpendReportController.php',
            'app-modules/generations/src/Support/DailySpendReport.php',
            'app-modules/pixelforge/src/Gateway/Http/UsageHttpClient.php',
            'app-modules/pixelforge/src/Support/Usage/UsageCheckRecorder.php',
            'app-modules/pixelforge/src/Console/Commands/ReconcileUsage.php',
            'resources/js/pages/admin/SpendReport.vue',
        ],
        prove: [
            'php artisan pixelforge:reconcile-usage --start=2026-11-01 --end=2026-11-30 --json writes one row per UTC day into pixelforge_usage_checks and exits non-zero when the two sides disagree.',
            'The report prints the provider\'s own figure beside the arithmetic this app recorded, so drift is visible instead of averaged away.',
            'A day is keyed by when the generation finished, which is the same day the user\'s ledger and the dashboard chart both count it in.',
        ],
    },
    {
        title: 'Balances',
        stretch: true,
        ask: 'Track a balance, sell credits, and refuse a generation the account cannot pay for.',
        where: [
            'config/wallet.php',
            'app-modules/finance/src/Actions/Wallet',
            'app-modules/finance/src/Support/Wallet/WalletTransactionIdempotency.php',
            'app-modules/finance/src/Console/Commands/VerifyCreditIntegrity.php',
            'app/Http/Controllers/Credits/CreditController.php',
            'resources/js/pages/credits/Index.vue',
            'resources/js/components/BuyCreditsDialog.vue',
        ],
        prove: [
            'A submission holds its worst-case cost before the provider is asked, so two tabs cannot spend the same dollar twice.',
            'Buying credits is a ledger write with an idempotency key, not an UPDATE on a balance column, and the history page shows every movement with the generation behind it.',
            'php artisan finance:verify-integrity recomputes each wallet from its own ledger; --fix writes the balance back where they disagree.',
            'When the real cost overran the hold, the capture still runs at full value: an account is allowed to go negative rather than the picture being quietly discounted.',
        ],
    },
];

/** A command and the one thing it answers. */
type Instruction = {
    command: string;
    covers: string;
};

const SUITE_COMMANDS: Instruction[] = [
    {
        command: 'composer ci:check',
        covers: 'The gate a pull request runs: front-end lint, vue-tsc, then everything below. Local and CI are the same chain.',
    },
    {
        command: 'composer test',
        covers: 'Pint in --test mode, PHPStan level 7 over app/ and every module\'s src/, then the suite.',
    },
    {
        command: 'php artisan test',
        covers: 'All three suites - Unit, Feature and Modules, the last of which discovers app-modules/*/tests on its own.',
    },
    {
        command: 'vendor/bin/pest tests',
        covers: 'The application layer: auth, settings, generating, history, credits, the admin report and this route.',
    },
    {
        command: 'vendor/bin/pest app-modules/finance/tests',
        covers: 'Money: nanodollar arithmetic, the casts that refuse a non-numeric column, the rate table, the estimator, the ledger and its audit.',
    },
    {
        command: 'vendor/bin/pest app-modules/generations/tests',
        covers: 'The domain: submission and holds, settlement, duplicate and out-of-order webhooks, the stale sweep, the image copy.',
    },
    {
        command: 'vendor/bin/pest app-modules/pixelforge/tests',
        covers: 'The provider: request shapes, every documented error mapped to a type, signature verification, usage reads, outbound recording.',
    },
    {
        command: 'npm run types:check',
        covers: 'vue-tsc over every page and component - the frontend is gated as hard as the PHP is analysed.',
    },
];

/** Where the awkward behaviour has a test rather than an argument. */
const HARD_CASES: Instruction[] = [
    {
        command: 'app-modules/generations/tests/Feature/Webhooks',
        covers: 'The same event twice, the two sides of a race, an event for a generation nobody recognises, a bad signature.',
    },
    {
        command: 'app-modules/finance/tests/Unit/Support/Money/NanoMoneyTest.php',
        covers: 'Markup, rounding direction, and the nine-decimal strings the provider actually sends.',
    },
    {
        command: 'app-modules/pixelforge/tests/Feature/PixelforgeImageGatewayTest.php',
        covers: '[fail] and [slow] against a faked provider response, and what each becomes in the app\'s vocabulary.',
    },
    {
        command: 'app-modules/generations/tests/Feature/PixelforgeReconciliationTest.php',
        covers: 'What this installation recorded against what Pixelforge says it billed.',
    },
    {
        command: 'tests/Feature/Admin/UsageReconciliationScheduleTest.php',
        covers: 'The nightly comparison runs on a box that has a key, and stays quiet on one that does not.',
    },
];

const TERMINALS: Instruction[] = [
    {
        command: 'composer dev',
        covers: 'The app server and the Vite dev server, together.',
    },
    {
        command: 'php artisan queue:work',
        covers: 'Submission and the image copy are queued jobs. With QUEUE_CONNECTION=database nothing moves without a worker.',
    },
    {
        command: 'php artisan schedule:work',
        covers: 'The cadence written in routes/console.php: pricing every ten minutes, stale generations every minute, usage at 00:20 UTC.',
    },
    {
        command: 'expose share http://localhost:8000',
        covers: 'One tunnel and the provider can reach a laptop; ngrok and Cloudflare Tunnel do the same job.',
    },
];

const WALKTHROUGH: string[] = [
    'Register, or run php artisan migrate --seed and sign in as test@example.com with the password password.',
    'The wallet starts at the configured grant - shown above - and the header reads it without a second request.',
    'Generate one image at 1024x1024 and low quality. The row is in history before the provider has answered.',
    'Watch it reach succeeded without a reload, then read the settled charge beside the estimate it was quoted.',
    'Open the ledger on /credits: a hold, its release, and the capture - three rows, not one netted number.',
    'Now make it fail: put [fail] in a prompt and confirm the cents come back and nothing is charged.',
    'Promote the account to admin and open /admin/report to see the same money from the operator\'s side.',
];

const KEYWORDS: Instruction[] = [
    {
        command: '[fail]',
        covers: 'A generation accepted and then failed. The row must end failed, the hold released, the charge zero.',
    },
    {
        command: '[slow]',
        covers: 'A long-running generation. This is what exercises the wait budget, the polling fallback and the stale sweep.',
    },
    {
        command: '[blocked]',
        covers: 'A content refusal. The row says which error, in words a user can act on, and still costs nothing.',
    },
    {
        command: '[duplicate]',
        covers: 'The same event delivered more than once. One settlement, one capture, one balance movement.',
    },
];

const READOUTS: Instruction[] = [
    {
        command: 'php artisan pixelforge:verify-config',
        covers: 'Whether this install can actually reach the provider - base URL, key, model, budgets, driver, secret - without generating an image.',
    },
    {
        command: 'php artisan pixelforge:refresh-pricing',
        covers: 'Pull the rate table now instead of waiting for the ten minute cadence.',
    },
    {
        command: 'php artisan generations:sync-stale --limit=50',
        covers: 'Ask the provider about rows that should have moved: the recovery path for a webhook that never arrived.',
    },
    {
        command: 'php artisan pixelforge:reconcile-usage --json',
        covers: 'The provider\'s bill against what this installation recorded, day by day.',
    },
    {
        command: 'php artisan finance:verify-integrity',
        covers: 'Every wallet against its own ledger. Add --fix to write the balance back.',
    },
];

const TABLES: Instruction[] = [
    {
        command: 'generations',
        covers: 'Both sides of every charge: estimated_provider_cost_nanodollars, provider_cost_nanodollars, estimated_charged_cents, max_charged_cents, charged_cents, hold_cents.',
    },
    {
        command: 'generation_webhook_events',
        covers: 'One row per event_id, whether its signature checked out, and what was done with it.',
    },
    {
        command: 'pixelforge_outbounds',
        covers: 'Every request this app made to the provider, with secrets redacted and bodies truncated on the way in.',
    },
    {
        command: 'pixelforge_usage_checks',
        covers: 'The daily verdict of the reconciliation - one row per UTC day, not one per run.',
    },
    {
        command: 'wallets · transactions',
        covers: 'The balance and the double-entry ledger behind it, including the meta that names each movement.',
    },
];

/**
 * Their published rubric, answered with the mechanism rather than an adjective.
 */
const RUBRIC: { criterion: string; evidence: string[] }[] = [
    {
        criterion: 'Correct money',
        evidence: [
            'No price is ever a float. Provider cost is an integer count of nanodollars on the row, cents in the wallet, and the arithmetic is bcmath.',
            'The rates a generation is billed at are copied onto the row when it is submitted, so a price change ten minutes later cannot restate what somebody was told.',
            'Every write that moves money carries an idempotency key, and settlement re-reads the row under a lock and refuses one that already has a settled_at.',
            'The estimate against the actual is kept as two numbers instead of one, because the gap between them is the only evidence of whether the estimator is honest.',
        ],
    },
    {
        criterion: 'Robustness',
        evidence: [
            'Each documented provider failure is its own type - RateLimited, Overloaded, ContentBlocked, NotFound, IdempotencyReused, TimedOutWaitingForGeneration - mapped once in the gateway rather than string-matched at call sites.',
            'Signatures are verified with the documented timestamp tolerance, and the delivery is recorded before anything reads its body, so a rejected event still leaves a trace.',
            'A lost webhook is not a lost generation: the terminal observer polls, a scheduled command sweeps stale rows, and an unknown event is resolved instead of dropped.',
            'Rate-limited and overloaded responses carry the provider\'s retry-after through to the retry path rather than turning into a stack trace.',
        ],
    },
    {
        criterion: 'Product sense and UX',
        evidence: [
            'What something costs is stated before the commitment and repeated after it, in the same three words throughout: estimate, hold, charge.',
            'Status updates without a reload, and a failure names which kind it was and whether a retry is worth the credits.',
            'A thin balance is a nudge with a route attached, not a form that refuses you at the last field.',
            'The provider\'s four test keywords are documented where a user would reach for them, and the starter prompts deliberately avoid all four.',
        ],
    },
    {
        criterion: 'Code quality',
        evidence: [
            'Three Composer modules with a declared dependency direction - finance, then pixelforge, then generations - each carrying its own src, config, migrations and tests.',
            'Classes are named for the question they answer: PriceEstimator, UserGenerationQuery, SignatureVerifier, ApplyWebhookEvent, SettleGenerationCost.',
            'Comments record why a decision was made and what breaks without it, which is the thing an interview walkthrough actually needs.',
            'The history is one commit per reviewable step, and the CI command chain is the same one a reviewer types locally.',
        ],
    },
];

/** What the tooling enforces, because cleanliness is a gate rather than a claim. */
const CLEANLINESS: Instruction[] = [
    {
        command: 'PHPStan level 7',
        covers: 'phpstan.neon analyses app/, all three modules\' src/, config/, database/ and routes/ - and the build fails on any error.',
    },
    {
        command: 'Pint, with a committed config',
        covers: 'pint.json is in the repository, so the style is enforced rather than preferred, and it runs in --test mode in CI.',
    },
    {
        command: 'Type-aware frontend lint',
        covers: 'vite.config.ts runs the linter with typeAware on and denyWarnings true, and vue-tsc gates every page and component.',
    },
    {
        command: 'One entry point, no scaffolding',
        covers: 'composer setup and composer ci:check are the whole interface: no Dockerfile, no Makefile, no shell script to keep in step.',
    },
    {
        command: 'Tests as the documentation',
        covers: 'Every module ships its own suite under app-modules/<name>/tests, and phpunit.xml discovers a new module without an edit.',
    },
];

/** The open questions the brief left deliberately, and what was decided. */
const DECISIONS: { decision: string; because: string }[] = [
    {
        decision: 'Nanodollars internally, cents only at the edges',
        because: 'Pixelforge costs land in fractions of a cent. Rounding them early is how a week of generations stops matching the usage endpoint, so the only rounding is upward, once, when a user is charged.',
    },
    {
        decision: 'bavix/laravel-wallet as the ledger',
        because: 'Locked, idempotent double-entry storage with transaction meta already existed. What had to be written was the vocabulary - hold, capture, release, top-up, adjust - and the integrity check over it.',
    },
    {
        decision: 'A hold is returned before a capture is taken',
        because: 'Netting the two into one number would hide the difference between what was quoted and what the picture cost, and that difference is what tells you the estimate needs recalibrating.',
    },
    {
        decision: 'Webhook first, database then HTTP when watching',
        because: 'The webhook is the prompt and free answer. Polling is only for the generation nobody has answered, which keeps request volume proportional to what is stuck rather than to what exists.',
    },
    {
        decision: 'One API key per environment',
        because: 'The brief asks that a deployed app\'s numbers reconcile exactly, and usage is reported per key. A shared key turns the admin report into an estimate of an estimate.',
    },
    {
        decision: 'Images copied to the public disk',
        because: 'The provider\'s URL expires about a day after completion. A history page that stops showing last month\'s work answers the brief less well than a file in storage.',
    },
];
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

            <section
                id="requirements"
                class="space-y-6 border-t border-border pt-12"
            >
                <div class="flex items-baseline gap-4">
                    <span
                        class="font-mono text-xs leading-none text-muted-foreground tabular-nums"
                        >02</span
                    >
                    <h2 class="text-xl font-semibold tracking-tight">
                        What the brief asked, and where it lives
                    </h2>
                </div>
                <p
                    class="max-w-3xl text-[15px] leading-7 text-muted-foreground"
                >
                    Four required deliverables and two stretch goals. Each one
                    names the files that answer it - every path a link into the
                    public repository - and the steps that prove it, in the order
                    a reviewer would take them.
                </p>

                <div class="grid gap-4">
                    <article
                        v-for="(requirement, index) in REQUIREMENTS"
                        :key="requirement.title"
                        class="space-y-4 rounded-lg border border-border bg-card p-5 sm:p-6"
                    >
                        <div
                            class="flex flex-wrap items-center justify-between gap-3"
                        >
                            <h3
                                class="flex items-baseline gap-3 text-base font-semibold tracking-tight"
                            >
                                <span
                                    class="font-mono text-xs text-muted-foreground tabular-nums"
                                    >{{
                                        String(index + 1).padStart(2, '0')
                                    }}</span
                                >
                                {{ requirement.title }}
                            </h3>
                            <Badge
                                :variant="
                                    requirement.stretch
                                        ? 'outline'
                                        : 'secondary'
                                "
                                class="font-normal"
                            >
                                {{
                                    requirement.stretch
                                        ? 'Stretch goal'
                                        : 'Required'
                                }}
                            </Badge>
                        </div>

                        <p
                            class="max-w-3xl text-sm leading-6 text-muted-foreground"
                        >
                            {{ requirement.ask }}
                        </p>

                        <div class="space-y-2">
                            <p
                                class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                            >
                                Where it lives
                            </p>
                            <ul class="flex flex-wrap gap-1.5">
                                <li
                                    v-for="path in requirement.where"
                                    :key="path"
                                >
                                    <a
                                        :href="sourceUrl(path)"
                                        target="_blank"
                                        rel="noreferrer"
                                        class="inline-flex items-center gap-1.5 rounded bg-muted px-1.5 py-1 font-mono text-xs break-all text-muted-foreground transition-colors hover:text-foreground"
                                    >
                                        {{ path }}
                                        <ExternalLink class="size-3 shrink-0" />
                                    </a>
                                </li>
                            </ul>
                        </div>

                        <div class="space-y-2 border-t border-border pt-4">
                            <p
                                class="text-xs tracking-[0.12em] text-muted-foreground uppercase"
                            >
                                How to prove it
                            </p>
                            <ol class="space-y-2">
                                <li
                                    v-for="(
                                        step, stepIndex
                                    ) in requirement.prove"
                                    :key="step"
                                    class="flex gap-3 text-sm leading-6"
                                >
                                    <span
                                        class="font-mono text-xs leading-6 text-muted-foreground tabular-nums"
                                        >{{ stepIndex + 1 }}</span
                                    >
                                    <span
                                        class="text-muted-foreground"
                                        >{{ step }}</span
                                    >
                                </li>
                            </ol>
                        </div>
                    </article>
                </div>
            </section>

            <section id="checks" class="space-y-6 border-t border-border pt-12">
                <div class="flex items-baseline gap-4">
                    <span
                        class="font-mono text-xs leading-none text-muted-foreground tabular-nums"
                        >03</span
                    >
                    <h2 class="text-xl font-semibold tracking-tight">
                        The checks that already run
                    </h2>
                </div>
                <p
                    class="max-w-3xl text-[15px] leading-7 text-muted-foreground"
                >
                    The suite is the shortest argument in the repository, and the
                    first command below is the one the pull request runs - so
                    nothing here asks a reviewer to trust a claim about a green
                    build.
                </p>

                <ul
                    class="grid gap-px overflow-hidden rounded-lg border border-border bg-border sm:grid-cols-2"
                >
                    <li
                        v-for="check in SUITE_COMMANDS"
                        :key="check.command"
                        class="bg-card p-5"
                    >
                        <p class="font-mono text-[13px] break-all">
                            <span class="select-none text-primary">$</span>
                            {{ check.command }}
                        </p>
                        <p class="mt-2 text-sm leading-6 text-muted-foreground">
                            {{ check.covers }}
                        </p>
                    </li>
                </ul>

                <div class="space-y-3">
                    <h3 class="text-sm font-semibold tracking-tight">
                        Where the awkward behaviour has a test rather than an
                        argument
                    </h3>
                    <ul
                        class="divide-y divide-border overflow-hidden rounded-lg border border-border"
                    >
                        <li
                            v-for="hard in HARD_CASES"
                            :key="hard.command"
                            class="flex flex-col gap-1 bg-card p-4 sm:flex-row sm:items-baseline sm:gap-6"
                        >
                            <a
                                :href="sourceUrl(hard.command)"
                                target="_blank"
                                rel="noreferrer"
                                class="font-mono text-xs break-all hover:underline"
                                >{{ hard.command }}</a
                            >
                            <span class="text-sm leading-6 text-muted-foreground"
                                >{{ hard.covers }}</span
                            >
                        </li>
                    </ul>
                </div>
            </section>

            <section
                id="walkthrough"
                class="space-y-6 border-t border-border pt-12"
            >
                <div class="flex items-baseline gap-4">
                    <span
                        class="font-mono text-xs leading-none text-muted-foreground tabular-nums"
                        >04</span
                    >
                    <h2 class="text-xl font-semibold tracking-tight">
                        Driving it by hand
                    </h2>
                </div>
                <p
                    class="max-w-3xl text-[15px] leading-7 text-muted-foreground"
                >
                    Submission and the image copy are queued jobs, three things
                    are on a schedule, and webhooks need a hostname the provider
                    can reach - so the build wants four terminals before the
                    five-minute path works.
                </p>

                <ul
                    class="grid gap-px overflow-hidden rounded-lg border border-border bg-border sm:grid-cols-2"
                >
                    <li
                        v-for="terminal in TERMINALS"
                        :key="terminal.command"
                        class="bg-card p-5"
                    >
                        <p class="font-mono text-[13px] break-all">
                            <span class="select-none text-primary">$</span>
                            {{ terminal.command }}
                        </p>
                        <p class="mt-2 text-sm leading-6 text-muted-foreground">
                            {{ terminal.covers }}
                        </p>
                    </li>
                </ul>

                <ol class="space-y-3">
                    <li
                        v-for="(step, stepIndex) in WALKTHROUGH"
                        :key="step"
                        class="flex gap-4 text-sm leading-6"
                    >
                        <span
                            class="flex size-5 shrink-0 items-center justify-center rounded border border-border font-mono text-[11px] leading-none text-muted-foreground tabular-nums"
                            >{{ stepIndex + 1 }}</span
                        >
                        <span class="max-w-3xl text-muted-foreground">{{
                            step
                        }}</span>
                    </li>
                </ol>
            </section>

            <section
                id="misbehave"
                class="space-y-6 border-t border-border pt-12"
            >
                <div class="flex items-baseline gap-4">
                    <span
                        class="font-mono text-xs leading-none text-muted-foreground tabular-nums"
                        >05</span
                    >
                    <h2 class="text-xl font-semibold tracking-tight">
                        Making the provider misbehave on purpose
                    </h2>
                </div>
                <p
                    class="max-w-3xl text-[15px] leading-7 text-muted-foreground"
                >
                    Pixelforge documents four words that change what a generation
                    does. They are the cheapest way to watch the money move under
                    pressure, and they are the same four the history page lists -
                    one list, not two that can drift apart.
                </p>

                <ul
                    class="grid gap-px overflow-hidden rounded-lg border border-border bg-border sm:grid-cols-2"
                >
                    <li
                        v-for="keyword in KEYWORDS"
                        :key="keyword.command"
                        class="bg-card p-5"
                    >
                        <p class="font-mono text-[13px] text-primary">
                            {{ keyword.command }}
                        </p>
                        <p class="mt-2 text-sm leading-6 text-muted-foreground">
                            {{ keyword.covers }}
                        </p>
                    </li>
                </ul>

                <div class="grid gap-8 lg:grid-cols-2">
                    <div class="space-y-3">
                        <h3 class="text-sm font-semibold tracking-tight">
                            Artisan read-outs
                        </h3>
                        <p class="text-sm leading-6 text-muted-foreground">
                            Each answers a question the UI cannot, and none of
                            them generates an image.
                        </p>
                        <ul class="space-y-2">
                            <li
                                v-for="readout in READOUTS"
                                :key="readout.command"
                                class="rounded-lg border border-border bg-card p-4"
                            >
                                <p class="font-mono text-[13px] break-all">
                                    <span
                                        class="select-none text-primary"
                                        >$</span
                                    >
                                    {{ readout.command }}
                                </p>
                                <p
                                    class="mt-1.5 text-sm leading-6 text-muted-foreground"
                                >
                                    {{ readout.covers }}
                                </p>
                            </li>
                        </ul>
                    </div>

                    <div class="space-y-3">
                        <h3 class="text-sm font-semibold tracking-tight">
                            What to look at in the database
                        </h3>
                        <p class="text-sm leading-6 text-muted-foreground">
                            One sqlite file, and every figure named below is a
                            column rather than a derived number - which is what
                            makes a disagreement visible.
                        </p>
                        <ul
                            class="divide-y divide-border overflow-hidden rounded-lg border border-border"
                        >
                            <li
                                v-for="table in TABLES"
                                :key="table.command"
                                class="bg-card p-4"
                            >
                                <p class="font-mono text-[13px]">
                                    {{ table.command }}
                                </p>
                                <p
                                    class="mt-1.5 text-sm leading-6 text-muted-foreground"
                                >
                                    {{ table.covers }}
                                </p>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>
        </div>
    </div>
</template>
