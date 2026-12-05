<?php

/*
| Proxies whose X-Forwarded-* headers are trusted (comma-separated IPs/CIDRs), read by
| Laravel's TrustProxies middleware. Empty = trust none, so a browser-supplied
| X-Forwarded-For never changes the client IP used for throttling and audit
| (THREAT_MODEL T-WEB-08). In Compose, set it to the dashboard network's CIDR.
*/
return [
    'proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', '')),
    ))),
];
