<?php

// The proxies whose X-Forwarded-For we believe (#246). Laravel's TrustProxies middleware reads this key on
// every request. Empty, the default, trusts nobody: the visitor's address is the one that connected to PHP,
// and no header can change it. The log-in throttle and the 24-hour address block rest on that address.
//
// Set TRUSTED_PROXIES in .env only when the host puts a proxy in front of PHP: the proxy's addresses or
// ranges, comma-separated (10.0.0.1,192.0.2.0/24). docs/operations.md says how to check. A wildcard ("*" or
// "**") would trust whoever connects, so anyone could pick the address they are counted under; it is
// ignored here on purpose.
return [
    'proxies' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
        fn (string $proxy) => $proxy !== '' && ! in_array($proxy, ['*', '**', 'REMOTE_ADDR'], true),
    )),
];
