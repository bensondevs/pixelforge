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
 */
export type GenerationRow = {
    uuid: string;
    prompt: string;
    referenceImages: string[];
    status: GenerationStatusValue;
    statusLabel: string;
    inProgress: boolean;
    size: GenerationSizeValue;
    sizeLabel: string;
    quality: GenerationQualityValue;
    qualityLabel: string;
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
 * A `Select` option built from an enum: `value` is what gets posted, `label` what gets read.
 */
export type Option<T extends string = string> = {
    value: T;
    label: string;
};
