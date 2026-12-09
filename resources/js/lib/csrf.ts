/**
 * The CSRF token, read from the document the page arrived in.
 *
 * Inertia attaches it to every visit on its own, so nothing here needs it - except a request that
 * is a plain `fetch`, and a live cost estimate is one of those: too small to be a page visit, too
 * frequent to navigate for. `resources/views/app.blade.php` puts the token in a meta tag for exactly
 * this call.
 *
 * It throws rather than returning an empty string. A missing tag means every estimate would come
 * back 419, and a page that then showed "could not price this" would be pointing at the wrong thing
 * entirely - the absence is the bug, and it should say so at the place it broke.
 */
export function csrfToken(): string {
    const tag = document.querySelector('meta[name="csrf-token"]');
    const token = tag?.getAttribute('content');

    if (!token) {
        throw new Error(
            'No csrf-token meta tag in the document, so this request cannot be authenticated.',
        );
    }

    return token;
}
