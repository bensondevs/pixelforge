/**
 * Comparing two equal-length windows, which is the only comparison a dashboard gets to make.
 *
 * The server sends both windows as plain counts; nothing about a trend is computed there, because a
 * percentage is a display choice rather than a fact about the account. What is *not* a display choice is
 * the case this exists for: a window that follows an empty one has no baseline, and `+∞%`, `+100%` or a
 * silent `0%` would each invent a number the previous window never held. So the answer is a direction the
 * card can draw and a percentage that may be absent.
 */

export type TrendDirection = 'up' | 'down' | 'flat' | 'none';

export type Trend = {
    direction: TrendDirection;
    /** Signed whole percent, or null when the earlier window has nothing to compare against. */
    percent: string | null;
};

/**
 * How one figure moved between two windows of the same length.
 *
 * Rounded to a whole percent: a dashboard comparing 14-day spans is asking "is this picking up or
 * slowing down", and "+0.4%" answers a question nobody asked while looking far more precise than a
 * fortnight of a handful of generations can be. A flat move reports `flat` rather than `+0%` so the card
 * can say "unchanged" instead of showing an arrow that points nowhere.
 */
export function trend(current: number, previous: number): Trend {
    if (previous === 0) {
        return { direction: 'none', percent: null };
    }

    const change = ((current - previous) / previous) * 100;
    const rounded = Math.round(change);

    if (rounded === 0) {
        return { direction: 'flat', percent: null };
    }

    return {
        direction: rounded > 0 ? 'up' : 'down',
        percent: `${rounded > 0 ? '+' : '-'}${Math.abs(rounded)}%`,
    };
}
