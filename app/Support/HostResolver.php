<?php

namespace App\Support;

/**
 * The addresses a hostname answers at, kept apart from the decision that reads them.
 *
 * A resolver is a fact about the machine this app runs on rather than about the url being checked - a
 * developer's box that answers every name with loopback would make every reference image on the internet
 * look internal - so the probe's host guard is only testable if the answer can be substituted. The
 * answer comes from libc rather than from a facade, so there is nowhere else to put it.
 *
 * Not `final` for that reason: the test doubles it.
 */
class HostResolver
{
    /**
     * Every address the name answers at, or an empty list when it answers nowhere.
     *
     * An IPv4 or IPv6 literal is its own one-element answer, which is what lets the caller's guard read
     * `http://[::1]/x.png` and `http://localhost/x.png` the same way.
     *
     * @return list<string>
     */
    public function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        return gethostbynamel($host) ?: [];
    }
}
