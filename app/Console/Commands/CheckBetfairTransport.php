<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class CheckBetfairTransport extends Command
{
    protected $signature = 'betfair:transport-health {--max-age=180 : Seconds without a transport heartbeat before restart is suggested}';

    protected $description = 'Read transport heartbeat independently of sport worker backlogs; never call the provider';

    public function handle(): int
    {
        $maxAge = filter_var($this->option('max-age'), FILTER_VALIDATE_INT);
        if ($maxAge === false || $maxAge < 75 || $maxAge > 3600) {
            $this->error('max-age must be between 75 and 3600 seconds.');

            return 2;
        }
        try {
            $connection = Cache::store('redis')->get('Betfair:racing:connection', []);
        } catch (Throwable) {
            $this->line(json_encode(['restart_suggested' => false, 'reason' => 'health_store_unavailable'], JSON_THROW_ON_ERROR));

            return 2;
        }
        $at = (int) ($connection['at'] ?? 0);
        $age = $at > 0 ? max(0, time() - $at) : null;
        $stalled = in_array($connection['state'] ?? '', ['connected', 'disconnected'], true) && $age !== null && $age > $maxAge;
        $this->line(json_encode(['restart_suggested' => $stalled, 'state' => $connection['state'] ?? 'unknown',
            'heartbeat_age_seconds' => $age, 'checked_at' => time()], JSON_THROW_ON_ERROR));

        return $stalled ? self::FAILURE : self::SUCCESS;
    }
}
