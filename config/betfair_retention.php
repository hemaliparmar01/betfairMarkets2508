<?php

return [
    'enabled' => (bool) env('BETFAIR_RETENTION_ENABLED', false),
    'pending_ttl_seconds' => max(30, (int) env('BETFAIR_PENDING_TTL_SECONDS', 300)),
    'quarantine_grace_seconds' => max(0, (int) env('BETFAIR_QUARANTINE_GRACE_SECONDS', 300)),
];
