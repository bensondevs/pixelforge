/**
 * Dates a page reads off the server, in the reader's own terms.
 *
 * Two shapes arrive from PHP and they are not interchangeable. A generation day is a bucket label -
 * `Y-m-d`, the day a row fell on in UTC, with no instant and no zone attached - while a timestamp is a
 * full ISO-8601 string with an offset. Each gets its own function here precisely because mixing them is
 * silent: `new Date('2026-12-03')` is UTC midnight, which formats as the previous evening anywhere west
 * of Greenwich, and a chart axis would quietly move a day's columns onto their neighbour.
 */

/** Axis labels read "Dec 3", short enough that thirty of them can share a row. */
const dayStamp = new Intl.DateTimeFormat(undefined, {
    month: 'short',
    day: 'numeric',
    timeZone: 'UTC',
});

const relative = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });

/** Coarsest first, so the largest unit that still says something wins. */
const UNITS: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['day', 86_400],
    ['hour', 3_600],
    ['minute', 60],
];

/**
 * A `Y-m-d` bucket label as the reader's month and day, still naming the same calendar day.
 *
 * Built through `Date.UTC` rather than `new Date(text)` so the string is read as a date and not as a
 * local instant, and the formatter is pinned to UTC for the same reason twice over. Anything that is not
 * a plain day label comes back untouched - a page would rather show an odd string than a wrong one.
 */
export function dayLabel(date: string): string {
    const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date);

    if (parts === null) {
        return date;
    }

    const [, year, month, day] = parts;

    return dayStamp.format(
        Date.UTC(Number(year), Number(month) - 1, Number(day)),
    );
}

/**
 * "3 hours ago", from an ISO-8601 timestamp, in the reader's zone.
 *
 * Anything under a minute reads "just now" rather than "43 seconds ago": on a dashboard the useful
 * signal is that this is the row you are waiting for, not how many seconds have gone by. A string the
 * runtime cannot read is returned as it came in, because a fabricated "just now" on a stale row is worse
 * than an ugly cell.
 */
export function timeAgo(iso: string): string {
    const then = new Date(iso).getTime();

    if (Number.isNaN(then)) {
        return iso;
    }

    const seconds = Math.round((then - Date.now()) / 1000);

    if (Math.abs(seconds) < 60) {
        return relative.format(0, 'second');
    }

    for (const [unit, size] of UNITS) {
        if (Math.abs(seconds) >= size) {
            return relative.format(Math.round(seconds / size), unit);
        }
    }

    return relative.format(seconds, 'second');
}
