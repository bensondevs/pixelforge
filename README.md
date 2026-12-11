# Pixelforge

A Laravel 13 application that sells asynchronous image generation through the Pixelforge API: a user
describes a picture, this app quotes it, holds credits against that quote, submits the job, learns how
it ended from a signed webhook (or by polling when the webhook does not arrive), copies the result to
its own storage, and settles an exact charge.

- **Deployed app:** https://pixelforge-production-jyhjtz.laravel.cloud/ — generations are left on it
  deliberately so the numbers here can be compared with Pixelforge's own records.
- **Repository:** https://github.com/bensondevs/pixelforge
- **Pixelforge account behind the deployed key:** bensondevs@gmail.com
- **CI:** ![tests](https://github.com/bensondevs/pixelforge/actions/workflows/tests.yml/badge.svg) (the
  `ci` job on `main`: `composer setup`, then `composer ci:check`)
- **The same handbook, rendered from the running install:** https://pixelforge-production-jyhjtz.laravel.cloud/
  reads its own config and says which base URL, model, queue driver, webhook endpoint and markup the
  deployed box is actually using. That page is `/`; it is public, and it never carries the key.

Required by the brief: the generate flow, exact per-generation charging, the webhook lifecycle, history.
Stretch goals that are also here: the admin spend report (`/admin/report`) and credit balances
(`/credits`). Purchases are simulated — there is no payment provider, and that is stated in
[Decisions](#decisions-with-the-alternative-named) rather than hidden.

---

## The invariant everything else follows from

Money is the criterion Pixelforge can check against their own ledger, so it is arithmetic, not opinion:

1. Each of the four billed token kinds is priced as `tokens × rate × 1000` nanodollars and **floored to
   a whole nanodollar per kind** — [`TokenPricer::costNanodollars()`](app-modules/finance/src/Support/Pricing/TokenPricer.php).
2. The four kinds are then summed **as integers**, so the provider cost is exact and has no float in it
   anywhere — [`NanoMoney`](app-modules/finance/src/Support/Money/NanoMoney.php) stores one integer.
3. `charge = ceil(provider cost × 1.25)` in whole cents. `markup_percent` and `charge_rounding` are
   config, printed on the landing page: [config/finance.php](app-modules/finance/src/../config/finance.php).
4. A generation that failed costs exactly **zero**, and the hold is still released.
5. A generation is charged **at most once**, however many ways its finish arrives — webhook, poll,
   stale-sync, retry.

The docs' worked example, by hand: 1,050 text tokens at \$5/1M, 765 image tokens at \$10/1M, 4,300
output tokens at \$40/1M and 2,400 reasoning tokens at \$12.50/1M is `$0.373875000` — and that string
is asserted digit-for-digit, with no database involved, in
[`PriceEstimatorTest`](app-modules/finance/tests/Unit/Support/Pricing/PriceEstimatorTest.php),
[`TokenPricerTest`](app-modules/finance/tests/Unit/Support/Pricing/TokenPricerTest.php) and
[`NanoMoneyTest`](app-modules/finance/tests/Unit/Support/Money/NanoMoneyTest.php) (373,875,000 nanodollars).

The floor is applied **per kind, not to the total**, because that is what the provider does: totalling
as floats first and rounding once would agree to eight decimal places and disagree on the ninth, and the
ninth place is the whole point of an audit.

## Where each grading criterion lives

| Criterion          | Implemented in                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      | Pinned by                                                                                                                                                                                                                                                           | One action that shows it                                         |
| ------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------- |
| Correct money      | [`SettleGenerationCost`](app-modules/generations/src/Actions/SettleGenerationCost.php), [`TokenPricer`](app-modules/finance/src/Support/Pricing/TokenPricer.php), [`PriceEstimator`](app-modules/finance/src/Support/Pricing/PriceEstimator.php)                                                                                                                                                                                                                                                    | `app-modules/finance/tests/Unit/Support/**`, [`SettleGenerationCostTest`](app-modules/generations/tests/Feature/Actions/SettleGenerationCostTest.php)                                                                                                               | `php artisan pixelforge:reconcile-usage` against `GET /v1/usage` |
| Robustness         | [`SignatureVerifier`](app-modules/pixelforge/src/Support/SignatureVerifier.php), [`RecordPixelforgeWebhook`](app-modules/generations/src/Http/Middleware/RecordPixelforgeWebhook.php), [`ApplyWebhookEvent`](app-modules/generations/src/Actions/Webhooks/ApplyWebhookEvent.php), [`DatabaseThenHttpGenerationWatcher`](app-modules/generations/src/Support/DatabaseThenHttpGenerationWatcher.php), [`SyncStaleGenerations`](app-modules/generations/src/Console/Commands/SyncStaleGenerations.php) | `app-modules/pixelforge/tests/**`, [`WebhookSettlementTest`](app-modules/generations/tests/Feature/Webhooks/WebhookSettlementTest.php), [`ResolveUnknownGenerationEventTest`](app-modules/generations/tests/Feature/Webhooks/ResolveUnknownGenerationEventTest.php) | Resend one delivery twice from the Pixelforge dashboard          |
| Product sense & UX | [`StoreGenerationRequest`](app/Http/Requests/Generations/StoreGenerationRequest.php), [`GenerationPresenter`](app-modules/generations/src/DataTransferObjects/GenerationPresenter.php), [`generate/Create.vue`](resources/js/pages/generate/Create.vue), [`generations/Show.vue`](resources/js/pages/generations/Show.vue), [`credits/Index.vue`](resources/js/pages/credits/Index.vue)                                                                                                             | [`GenerateTest`](tests/Feature/Generations/GenerateTest.php), [`CreditTest`](tests/Feature/Credits/CreditTest.php), [`DashboardTest`](tests/Feature/DashboardTest.php)                                                                                              | Open `/generate` and watch the estimate move before you submit   |
| Code quality       | three path modules under `app-modules/`, one decision per class                                                                                                                                                                                                                                                                                                                                                                                                                                     | CI: Pint, PHPStan level 7, 637 tests                                                                                                                                                                                                                                | `composer ci:check`                                              |

## The 15-minute review tour

Read in this order; each stop is one decision.

1. [routes/generations.php](routes/generations.php) — where the throttles live and why the image probe
   has its own.
2. [StoreGenerationRequest](app/Http/Requests/Generations/StoreGenerationRequest.php) + [GenerationValidationRules](app/Concerns/GenerationValidationRules.php) —
   the 4,000-character prompt cap and a reference-image cap read from config, which is what the hold is
   estimated against.
3. [SubmitGeneration](app-modules/generations/src/Actions/SubmitGeneration.php) — writes the row, holds
   credits under idempotency key `"{uuid}:hold"`, then queues the provider call. A row exists before any
   network request, so a crash cannot lose money silently.
4. [PixelforgeImageGateway](app-modules/pixelforge/src/Gateway/PixelforgeImageGateway.php) — the only
   place the AI SDK is asked to talk to Pixelforge, and the only place a provider error becomes a domain
   exception.
5. [DatabaseThenHttpGenerationWatcher](app-modules/generations/src/Support/DatabaseThenHttpGenerationWatcher.php)
   — waits on the database first and only then polls the API, because the webhook usually wins and a
   second GET for the same answer is a request nobody needed.
6. [routes/webhooks.php](routes/webhooks.php) → [RecordPixelforgeWebhook](app-modules/generations/src/Http/Middleware/RecordPixelforgeWebhook.php)
   → [PixelforgeWebhookController](app-modules/generations/src/Http/Controllers/PixelforgeWebhookController.php)
   — the body is hashed **before** it is decoded, every delivery is recorded whether or not it is acted
   on, and an event about a generation nobody recognises answers `202 unmatched` and queues a lookup
   instead of being dropped.
7. [ApplyWebhookEvent](app-modules/generations/src/Actions/Webhooks/ApplyWebhookEvent.php) — one receipt
   row, four distinguishable outcomes (`applied`, `ignored_duplicate`, `ignored_stale`, `unmatched`), and
   `applied_at` as the dedupe gate.
8. [ApplyGenerationState](app-modules/generations/src/Actions/ApplyGenerationState.php) + [GenerationStatus](app-modules/generations/src/Enums/GenerationStatus.php)
   — the enum's ordering is the single rule that stops a late `processing` event from moving a finished
   generation backwards.
9. [SettleGenerationCost](app-modules/generations/src/Actions/SettleGenerationCost.php) — locks the row,
   returns at once if `settled_at` is set, releases the hold as `"{uuid}:release"`, then captures
   `"{uuid}:capture"`. Release and capture are two ledger entries on purpose.
10. [The wallet actions](app-modules/finance/src/Actions/Wallet) — hold, capture, release, top-up, grant,
    adjust; every one takes an idempotency key.
11. [StoreGenerationImage](app-modules/generations/src/Jobs/StoreGenerationImage.php) — copies the PNG to
    this app's own disk under `generations/{uuid}.png`, and refuses when the provider URL has already
    expired.
12. [SpendReportController](app/Http/Controllers/Admin/SpendReportController.php) +
    [RecordedDailyGenerationCost](app-modules/generations/src/Support/RecordedDailyGenerationCost.php) —
    a generation counts on the UTC day it **finished**: `date(coalesce(completed_at, created_at))`.
13. [generate/Create.vue](resources/js/pages/generate/Create.vue) and
    [generations/Show.vue](resources/js/pages/generations/Show.vue) — what a user is told, and when.

## Run it yourself

```bash
composer setup     # install, copy .env, key:generate, migrate, npm install, npm run build
php artisan serve  # plus, in other terminals:
php artisan queue:work
php artisan schedule:work
```

- **PHP 8.4.1 minimum** — the lock resolves `symfony/* v8.2.0`, which requires it, and `.php-version`
  pins 8.5. CI runs 8.5 with `bcmath, intl, pdo_sqlite, sqlite3, zip`. **Node 24** (CI's version; there
  is no `engines` key to disagree with). `ext-bcmath` is required, not optional: it is the money math.
- **Order matters:** `resources/js/routes` and `resources/js/actions` are Wayfinder-generated and
  gitignored, so `npm run build` (or `php artisan wayfinder:generate`) has to run before
  `npm run types:check`. `composer setup` does this; a bare clone that skips the build will fail
  `vue-tsc` on a missing module, which is not a bug in the app.
- **Three scheduled commands, and why each exists** ([routes/console.php](routes/console.php)):
    | Command                      | Cadence         | Why                                                                                                     |
    | ---------------------------- | --------------- | ------------------------------------------------------------------------------------------------------- |
    | `pixelforge:refresh-pricing` | every 10 min    | Pixelforge publishes rates and says they change; the table every estimate uses is fetched, not deployed |
    | `generations:sync-stale`     | every minute    | a lost webhook otherwise holds credits against a generation that will never finish                      |
    | `pixelforge:reconcile-usage` | 00:20 UTC daily | the provider's bill is the one number this app cannot recompute                                         |
- **Webhooks need a tunnel locally.** Point the key's webhook URL at something like
  `ngrok http 8000`/`expose`, set `PIXELFORGE_WEBHOOK_SECRET` to that key's signing secret, and use **one
  key per environment** — `GET /v1/usage` reports per key, so a shared key makes a local test look like
  production spend.
- New accounts are granted `finance.signup_credits` (1,000 cents) so the flow is usable before a fake
  purchase; that grant is what [`GrantSignupCreditsTest`](app-modules/finance/tests/Feature/GrantSignupCreditsTest.php)
  exists for.

### Environment

The project-specific knobs. Everything else in [.env.example](.env.example) is framework defaults.

| Variable                                                         | Default                                | Read by                                                                        |
| ---------------------------------------------------------------- | -------------------------------------- | ------------------------------------------------------------------------------ |
| `AI_PROVIDER` / `PIXELFORGE_MODEL`                               | `pixelforge` / `pixelforge-image-1`    | which gateway a generation uses                                                |
| `PIXELFORGE_BASE_URL`                                            | `https://pixelforge.promptedit.dev/v1` | [config/ai.php](config/ai.php)                                                 |
| `PIXELFORGE_API_KEY` / `PIXELFORGE_WEBHOOK_SECRET`               | —                                      | the provider, and the HMAC over `"{t}.{raw body}"`                             |
| `PIXELFORGE_HTTP_TIMEOUT` / `PIXELFORGE_CONNECT_TIMEOUT`         | `20` / `5`                             | outbound calls                                                                 |
| `PIXELFORGE_WAIT_TIMEOUT` / `PIXELFORGE_POLL_INTERVAL`           | `120` / `2`                            | the SDK's synchronous wait budget                                              |
| `PIXELFORGE_WEBHOOK_TOLERANCE`                                   | `300`                                  | how stale a signed delivery may be                                             |
| `PIXELFORGE_RECORD_OUTBOUNDS` / `PIXELFORGE_OUTBOUND_BODY_LIMIT` | `true` / `20000`                       | what this app sent, kept so a disputed bill is answerable                      |
| `GENERATIONS_STALE_AFTER_SECONDS`                                | `120`                                  | the cut-off `generations:sync-stale` uses                                      |
| `GENERATIONS_IMAGE_DISK` / `GENERATIONS_IMAGE_PATH`              | `public` / `generations`               | where the app's own copy of a picture lives (needs `php artisan storage:link`) |
| `GENERATIONS_MAX_REFERENCE_IMAGES`                               | `4`                                    | the cap the hold is estimated against                                          |

## Test it — automated

637 tests, 2,772 assertions, 79 test files. The suite is **Pest closures**; `phpunit.xml` is runner
config only, and its `Modules` suite globs `app-modules/*/tests`, so a new module is covered without
anyone editing config.

| Command                                                | What it answers                                                                  |
| ------------------------------------------------------ | -------------------------------------------------------------------------------- |
| `php artisan test`                                     | everything                                                                       |
| `vendor/bin/pest tests`                                | HTTP layer: auth, settings, credits, dashboard, admin report, pages              |
| `vendor/bin/pest app-modules/finance/tests`            | pricing arithmetic, casts, wallet ledger, integrity                              |
| `vendor/bin/pest app-modules/generations/tests`        | submit → settle lifecycle, webhooks, stale sync, image storage                   |
| `vendor/bin/pest app-modules/pixelforge/tests`         | the provider client, error mapping, signature verification, usage reconciliation |
| `vendor/bin/pint --parallel --test`                    | house style, 287 files                                                           |
| `COLUMNS=200 vendor/bin/phpstan analyse --no-progress` | level 7 over `app/` and `app-modules/*/src`                                      |
| `npm run check && npm run types:check`                 | frontend formatting/lint, then `vue-tsc --noEmit`                                |
| `composer ci:check`                                    | all of the above, in CI's order                                                  |

Two honest limits of the suite: feature tests run `withoutVite()`, so a page component that does not
exist still passes its route test — which is why the landing page is verified in a browser as well
([`HomeTest`](tests/Feature/HomeTest.php) pins the props and the absence of the key, not the chunk). And
Fortify-dependent tests guard themselves with `skipUnlessFortifyHas(...)`; a skip there is a feature
switch, not a passing test.

## Test it — by hand, in order

On the deployed URL. Every step names the answer, not just the action.

1. **Register** at `/register`. Expected: straight into `/dashboard` with the `$10.00` signup credit, and
   `/generate` usable on the same minute — no verification click. `email_verified_at` stays null in the
   database; nothing gates on it ([`EmailVerificationTest`](tests/Feature/Auth/EmailVerificationTest.php)).
2. **Buy credits** at `/credits`. Expected: a preset adds whole cents, the ledger gains one row with a
   stable uuid, and a refresh does not add a second.
3. **Generate** at `/generate`, quality _high_, size _1024x1024_. Expected: the estimate moves as you
   type and as you change size/quality, and it is a **bracket** — the hold is priced against the worst
   case, because text and reasoning token counts are only known after the fact.
4. Add the `[succeed]` keyword and submit. Expected: a detail page that shows a status changing, then a
   picture served from **this app's** disk (`/storage/generations/{uuid}.png`, not the provider's URL,
   which dies in about 24 hours). Then in `/credits`: exactly one release and one capture for that uuid,
   and `charged = ceil(cost × 1.25)`.
5. **`[fail]`**. Expected: accepted, then failed. Ledger delta zero. The hold is released and nothing is
   captured.
6. **`[blocked]`**. Expected: `400` at submit, no row created, no credit held.
7. **`[overloaded]`**. Expected: a `503` with `Retry-After`, retried with the **same** `Idempotency-Key`,
   no orphan row.
8. **`[duplicate]`**. Expected: every event arrives twice, one capture. Then resend a
   `generation.succeeded` from the Pixelforge dashboard: the receipt answers `ignored_duplicate` and no
   money moves. Resend `generation.processing` _after_ a succeeded: `ignored_stale`, and the status never
   moves backwards.
9. **`[slow]`**, then wait past the 120-second stale window with no webhook. Expected:
   `generations:sync-stale` settles it — this is the backstop for a delivery nobody received.
10. **Four submissions at once.** Expected: the provider's concurrency limit (3 in flight per key) is
    reached, and the user reads an explanation with a retry, not a 500.
11. **Drain the balance** below the estimate and submit again. Expected: the form refuses with a reason
    and the fund link; nothing reaches the provider.
12. **`/admin/report`** (needs a user with `is_admin = true`). Expected: charged, provider cost and
    margin per UTC day, a generation counted on the day it **completed**, and any day this app never
    reconciled sitting visibly in the spend table.

## Reconcile my numbers against yours

This is the section for "we will check them against our own records".

```bash
curl -s -H "Authorization: Bearer $PIXELFORGE_API_KEY" \
  "$PIXELFORGE_BASE_URL/v1/usage?start_date=2026-12-01&end_date=2026-12-10" | jq

php artisan pixelforge:verify-config    # how this install would talk to Pixelforge: base URL, key set?,
                                        # webhook secret set?, reachable?, timeouts, queue connection
php artisan finance:verify-integrity    # every wallet equals its own transaction history
php artisan pixelforge:reconcile-usage  # per-UTC-day sum of provider_cost_nanodollars vs cost_usd
```

Clean means: `verify-integrity` reports no wallet out of balance; `reconcile-usage` exits 0 and records
no drift, agreeing with `GET /v1/usage` to nine decimal places **including zero rows**; and per user,
`purchased − charged` is the number `/credits` displays. A drift is not smoothed over — the command
exits non-zero, and the finding lands in `pixelforge_usage_checks` for the admin report to show.

## Decisions, with the alternative named

- **Integer nanodollars + bcmath**, not floats and not rounded cents. _Costs:_ a cast and a helper to
  read. _Rejected:_ `decimal:9` columns, which reintroduce float arithmetic on the way in and out.
- **`ceil` to the cent, never round-half.** A quote may round against the user; a bill never rounds
  away from them, so the app cannot lose money to rounding on 4,300-token rows.
- **Hold the worst case, show a bracket.** _Rejected:_ holding the midpoint, which is cheaper-looking and
  lets a real bill exceed the balance.
- **Release and capture are two ledger entries.** _Rejected:_ one netted entry, which would destroy the
  only evidence of whether the estimate was calibrated.
- **`generation_webhook_events` is a receipt with four outcomes**, and `applied_at` — not the row's
  existence — is the dedupe gate. _Rejected:_ dropping unrecognised deliveries, which is what turns an
  out-of-order event into permanently missing money.
- **Status ordering lives in the enum**, so "no downgrade" is one rule in one place rather than a
  comparison at each write site.
- **No rate limiter on the webhook route**, deliberately: a limiter would convert Pixelforge's retry
  curve into dropped terminal events. The `api` group gives it route-model binding and nothing else, and
  verification happens before the body is read.
- **Copy images to our own disk** because the provider URL expires in ~24h. _Costs:_ storage; hence
  `GENERATIONS_IMAGE_DISK`/`IMAGE_PATH`.
- **Prices come from the provider's cached table** (`HttpPricingSnapshot` → `CachedPricingSnapshot` →
  the config floor), never hardcoded numbers. An outage leaves the last good table in place.
- **A balance is allowed to go negative** and the overrun is visible in the admin report. _Rejected:_
  silently charging less than the work cost.
- **Registration does not force an email-verification click.** `Features::emailVerification()` is off, so
  the notice/verify/resend routes do not exist, no mail is sent on sign-up, and the feature groups run
  `auth` alone. A gate that needs a working inbox is a door with no handle on a demo box — a reviewer has
  to reach `/generate` the minute they register. _Costs:_ an unconfirmed address can mint test credits,
  which is only affordable to say because there is no payment provider. _Kept:_ the column and its
  meaning — editing the address still clears `email_verified_at`, so turning the feature back on is a
  config line, not a migration.
- **No payment provider.** `/credits` mints test credits and labels them as such.

## Try to break it

| Attack                                                                       | Expected                                                                                                                | Pinned by                                                                                                                                        |
| ---------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| POST an unsigned body to `/webhooks/pixelforge`                              | `400`, receipt stored with `signature_valid = false`, no row moved                                                      | [`SignatureVerifierTest`](app-modules/pixelforge/tests/Unit/Support/SignatureVerifierTest.php)                                                   |
| Replay a valid signature with an old timestamp                               | rejected outside the tolerance window; every `v1` candidate is tried inside it, which is how a secret rotation survives | same file                                                                                                                                        |
| Decode the JSON, re-encode it, sign that                                     | rejected — the digest covers the exact bytes received                                                                   | same file                                                                                                                                        |
| Send `processing` after `succeeded`                                          | `ignored_stale`; status never moves backwards                                                                           | [`PixelforgeWebhookTest`](app-modules/generations/tests/Feature/Webhooks/PixelforgeWebhookTest.php)                                              |
| Send the same event twice                                                    | one capture, one release                                                                                                | [`WebhookSettlementTest`](app-modules/generations/tests/Feature/Webhooks/WebhookSettlementTest.php)                                              |
| Event for a generation this app never saw                                    | `202 {"status":"unmatched"}` + a queued lookup, not a drop                                                              | [`ResolveUnknownGenerationEventTest`](app-modules/generations/tests/Feature/Webhooks/ResolveUnknownGenerationEventTest.php)                      |
| Settle the same generation twice                                             | the second call returns on `settled_at`                                                                                 | [`SettleGenerationCostTest`](app-modules/generations/tests/Feature/Actions/SettleGenerationCostTest.php)                                         |
| 4,001-character prompt, 5 reference images, a non-URL or non-image reference | validation error before any provider call                                                                               | [`GenerateTest`](tests/Feature/Generations/GenerateTest.php), [`ReferenceImageCheckTest`](tests/Feature/Generations/ReferenceImageCheckTest.php) |
| Submit past the concurrency limit                                            | a readable message and a retry, no orphan row                                                                           | [`GenerateTest`](tests/Feature/Generations/GenerateTest.php)                                                                                     |
| Drain the balance while a generation is in flight                            | the overrun is captured and shown, never quietly reduced                                                                | [`CreditTest`](tests/Feature/Credits/CreditTest.php)                                                                                             |
| Kill the worker mid-submit                                                   | the row exists with a hold; nothing is charged for work that never happened                                             | [`SubmitGenerationTest`](app-modules/generations/tests/Feature/Actions/SubmitGenerationTest.php)                                                 |

## Known limits, and what I would change next

- **Purchases are simulated.** No Stripe, no webhook from a payment provider — so the money story here is
  complete on the cost side and deliberately fake on the revenue side.
- **Queue and scheduler must be running.** With `QUEUE_CONNECTION=database`, a missing worker means
  generations sit in `submitting` and stale rows never get polled; `schedule:work` is not optional.
- **Storage is single-node and local.** Copies go to one disk under `storage/app/public`; there is no
  CDN, no dedupe, and **no retention policy** — pictures are kept until something deletes them.
- **The rate table is only as fresh as the last successful refresh.** A long provider outage plus a price
  change means quoting from a stale table; the config floor keeps it from being nonsense, not from being
  wrong.
- **`reconcile-usage` compares bills, it does not chase them.** Drift is recorded and displayed; nobody is
  refunded automatically, on purpose.

With another week, in order of value: (1) a real payment provider behind the existing `TopUpCredits`
idempotency key, (2) image copies to object storage with the disk config untouched, (3) a retention job,
because "we keep every generated picture forever" is a policy decision that is currently implicit.

## How this was built

The build was AI-assisted, and every line in it is mine to explain — the tour above is the map I would
use to do that. Nothing in the money path is delegated to a helper whose arithmetic the reviewer cannot
read in one sitting, which is the reason there are 637 tests rather than a paragraph claiming they exist.
