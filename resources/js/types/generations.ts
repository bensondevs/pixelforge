/**
 * The five `GenerationStatus` cases, kept in step with
 * `PromptEdit\Generations\Enums\GenerationStatus`.
 */
export type GenerationStatusValue =
    | 'submitting'
    | 'queued'
    | 'processing'
    | 'succeeded'
    | 'failed';

/**
 * The three `GenerationSize` values - pixel dimensions, spelled as the provider takes them.
 */
export type GenerationSizeValue = '1024x1024' | '1536x1024' | '1024x1536';

export type GenerationQualityValue = 'low' | 'medium' | 'high';

/**
 * One generation, key for key with `GenerationPresenter::toArray()`.
 *
 * Money leaves the server in pairs: an integer a program can sum and a string a human should read.
 * A `null` in the `actual` columns does not mean "free", it means "not settled yet" - the row is
 * still held. The presenter decides which picture to show, so `image.expired` is the only case a
 * page has to label: a url that once existed and no longer resolves. `prompt` and `referenceImages`
 * are the row's own words: what was asked for, in the order it was attached.
 *
 * `createdAt` is when the row was written and `completedAt` when the provider said the picture was
 * done - both ISO-8601 with an offset, so a page formats them in the reader's zone. A null
 * `completedAt` means the generation has not finished, not that it finished at an unknown time.
 */
export type GenerationRow = {
    uuid: string;
    prompt: string;
    referenceImages: string[];
    status: GenerationStatusValue;
    statusLabel: string;
    inProgress: boolean;
    createdAt: string | null;
    completedAt: string | null;
    size: GenerationSizeValue;
    sizeLabel: string;
    quality: GenerationQualityValue;
    qualityLabel: string;
    qualityDescription: string;
    user: {
        id: number;
        name: string;
        email: string;
    } | null;
    image: {
        url: string | null;
        stored: boolean;
        expired: boolean;
    };
    estimated: {
        costNanodollars: number | null;
        costUsd: string | null;
        chargedCents: number | null;
        charged: string | null;
        maxChargedCents: number | null;
    };
    actual: {
        costNanodollars: number | null;
        costUsd: string | null;
        chargedCents: number | null;
        charged: string | null;
    };
    markupPercent: number;
    error: {
        code: string | null;
        message: string | null;
    };
};

/**
 * The history list as `GenerationController::index()` hands it over: four urls you can put straight
 * on a button, and the page numbers in `meta`. `from`/`to` are null on an empty page.
 */
export type GenerationPaginator = {
    data: GenerationRow[];
    links: {
        first: string;
        last: string;
        prev: string | null;
        next: string | null;
    };
    meta: {
        currentPage: number;
        from: number | null;
        lastPage: number;
        path: string;
        perPage: number;
        to: number | null;
        total: number;
    };
};

/**
 * What one billed token type would cost at the worst case. `nanodollars` is the number to sum,
 * `usd` the provider's own nine-decimal string, which carries no currency sign.
 */
export type EstimateBreakdownLine = {
    tokens: number;
    nanodollars: number;
    usd: string;
};

/**
 * The four token types Pixelforge bills, keyed as `TokenPricer::TOKEN_TYPES` spells them.
 */
export type EstimateTokenType =
    | 'input_text_tokens'
    | 'input_image_tokens'
    | 'output_tokens'
    | 'reasoning_tokens';

/**
 * `PriceEstimate::toArray()` - what a generation that has not been submitted yet would cost.
 *
 * The `min*` values are the same arithmetic on the lower bounds so a page can say "about $0.36, at
 * most $0.47" rather than pretending to know. `maxChargedCents` is what the hold is for.
 */
export type PriceEstimate = {
    providerCostNanodollars: number;
    minProviderCostNanodollars: number;
    providerCostUsd: string;
    chargedCents: number;
    minChargedCents: number;
    maxChargedCents: number;
    charged: string;
    minCharged: string;
    breakdown: Record<EstimateTokenType, EstimateBreakdownLine>;
};

/**
 * One row of the admin spend report's money, key for key with `DailySpendReport::money()`.
 *
 * The same two money spellings as everywhere else: cents for `charged`/`profit`, formatted by
 * `CreditFormatter` with the sign in front of the currency (minus 3 cents prints as a leading minus
 * and a dollar amount), and raw nanodollars for the provider cost, printed as the nine-decimal string `NanoMoney::toUsdString(9)` produces - no sign,
 * no grouping, because it is a transcription of what the provider billed rather than a wallet amount.
 *
 * `profitCents` is the window's charge minus the window's cost rounded up as a whole, so it can differ
 * by a cent from the same arithmetic done per row on purpose: rounding every row up before adding would
 * claim this app made less than it did.
 */
export type SpendTotals = {
    generations: number;
    chargedCents: number;
    charged: string;
    providerCostNanodollars: number;
    providerCostUsd: string;
    profitCents: number;
    profit: string;
};

/**
 * A day of that report. `date` is the UTC calendar day as `Y-m-d`, which is a bucket label rather than
 * an instant - parsing it into a Date would move rows across a midnight the query never crossed.
 */
export type SpendDay = SpendTotals & { date: string };

/** The same money grouped by the account that spent it, biggest bill first. */
export type SpendUser = SpendTotals & {
    id: number;
    name: string;
    email: string;
};

/**
 * One UTC day the reconcile run compared with Pixelforge's own accounting.
 *
 * `providerCostNanodollars` is what the provider's bill claims for the day - a different source from
 * `SpendTotals.providerCostNanodollars`, which is what this installation wrote down from generation
 * responses. `driftNanodollars` is the first minus the second, and the only money figure on the report
 * that can go negative: either side can be the one that is short.
 */
export type SpendUsageCheck = {
    date: string;
    providerGenerations: number;
    providerCostNanodollars: number;
    providerCostUsd: string;
    recordedCostNanodollars: number;
    recordedCostUsd: string;
    driftNanodollars: number;
    driftUsd: string;
    checkedAt: string;
};

/**
 * The kept comparisons for a window, oldest day first.
 *
 * A day the run never wrote is absent rather than zero-filled - "nobody compared this day" is not the
 * same statement as "the two sides agreed", and a row of zeros would look like the second one.
 */
export type SpendReconciliation = {
    lastCheckedAt: string | null;
    days: SpendUsageCheck[];
};

/**
 * A `Select` option built from an enum: `value` is what gets posted, `label` what gets read.
 */
export type Option<T extends string = string> = {
    value: T;
    label: string;
};

/**
 * The sentence for each `GenerationQuality`, keyed by the value the form posts - `GenerationQuality::descriptions()`.
 *
 * The note under the quality picker has to follow the selection, so it is looked up rather than
 * carried on the option itself: one list of levels, one sentence per level.
 */
export type QualityDescriptions = Record<GenerationQualityValue, string>;

/**
 * A starter sentence for the prompt box - `App\Support\PromptSuggestions::all()`.
 *
 * `title` is the chip's label, `prompt` the text that lands in the textarea when it is clicked. Both are
 * the server's copy: the chips are a suggestion, not a template the page invents.
 */
export type PromptSuggestion = {
    title: string;
    prompt: string;
};

/**
 * The four answers the reference-image probe gives back, keyed to `ReferenceImageInspector`.
 *
 * `ok` read a picture's bytes, `not-an-image` read something else, `unreachable` asked and got no answer,
 * and `blocked` was never asked because the address belongs to a network this app does not read from.
 */
export type ReferenceImageStatus =
    | 'ok'
    | 'not-an-image'
    | 'unreachable'
    | 'blocked';

/**
 * One verdict, key for key with `InspectReferenceImageController`.
 *
 * `format` and `contentType` are what the host actually gave - the first by the bytes, the second by the
 * header - and `message` is the sentence for the row, which is the only field a user is certain to read.
 */
export type ReferenceImageVerdict = {
    url: string;
    status: ReferenceImageStatus;
    format: string | null;
    contentType: string | null;
    message: string;
};
