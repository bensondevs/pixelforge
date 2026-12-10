/**
 * One UTC day of this account's own activity, key for key with
 * `UserGenerationQuery::dailyActivity()`.
 *
 * `date` is a bucket label rather than an instant, exactly as `SpendDay` documents: parsing it into a
 * local `Date` would move a column across a midnight the query never crossed, so it is rendered by
 * `dayLabel()`, which formats it in UTC.
 *
 * A day with no finished generations still arrives, with both counts at zero. That is the server's
 * doing, not padding: a chart that only drew the days that had rows would turn a quiet fortnight into
 * three busy columns.
 */
export type DashboardActivityDay = {
    date: string;
    succeeded: number;
    failed: number;
    chargedCents: number;
    charged: string;
};

/**
 * `UserGenerationQuery::totals()` - one window, counted in one pass.
 *
 * `generations` is every row the window holds, which is why it can exceed `succeeded + failed`: a row
 * still in flight has no outcome to count yet, and `running` is how many of them there are. Money is
 * only ever captured money, so an unsettled row contributes nothing to `chargedCents`.
 */
export type DashboardTotals = {
    generations: number;
    succeeded: number;
    failed: number;
    running: number;
    chargedCents: number;
    charged: string;
};

/**
 * `UserGenerationQuery::lifetime()` - the account as a whole.
 *
 * This is what lets the page tell a brand-new account apart from a quiet week, which are two different
 * screens wearing the same URL. `lastAskedAt` is when the newest row was written, not when it finished,
 * and null when the account has never asked for anything.
 */
export type DashboardLifetime = {
    generations: number;
    chargedCents: number;
    charged: string;
    lastAskedAt: string | null;
};

/**
 * The two metrics the activity chart can draw from the same rows: how many pictures finished, and what
 * they cost.
 */
export type DashboardMetric = 'generations' | 'spend';
