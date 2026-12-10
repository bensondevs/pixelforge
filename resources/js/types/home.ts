/**
 * `HomeController::facts()` — this installation's provider connection and money rules.
 *
 * Every value here is read out of config at request time, which is the whole point: the webhook URL
 * differs between a laptop behind a tunnel and the deployed host, and the budgets come from
 * environment variables. Nothing secret is in here by construction - `apiKeyConfigured` and
 * `webhookSecretConfigured` say whether a credential exists without carrying it, because the page that
 * renders them is public and signed out.
 */
export type HomeFacts = {
    environment: string;
    queueConnection: string;

    provider: string;
    model: string;
    baseUrl: string;
    apiKeyConfigured: boolean;
    webhookSecretConfigured: boolean;
    webhookUrl: string;
    webhookToleranceSeconds: number;
    waitTimeoutSeconds: number;
    pollIntervalSeconds: number;
    staleAfterSeconds: number;
    maxReferenceImages: number;

    markupPercent: number;
    chargeRounding: string;
    creditUnit: string;
    signupCreditsCents: number;
    lowBalanceCents: number;
    purchasePresets: number[];

    /** Whether the refreshed provider table is in the cache, or the config fallback is what prices. */
    pricingCached: boolean;

    /** US dollars per 1M tokens, keyed exactly as the provider's `GET /v1/pricing` payload names them. */
    pricingRates: Record<string, string>;
};
