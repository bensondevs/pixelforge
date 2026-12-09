/**
 * Cents as currency text, in the shape `CreditFormatter::usd()` writes.
 *
 * Every money figure that arrives from the server is already formatted, so this exists only for the
 * numbers a page has to work out for itself - the total beside a filtered list, the balance after a
 * hold. Those have to look like their neighbours: sign outside the symbol, two decimals, thousands
 * grouped. A page that divided by 100 inline would be one missing `toFixed` away from reading `$0.4`.
 */
export function usd(cents: number): string {
    return new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency: 'USD',
    }).format(cents / 100);
}
