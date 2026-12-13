<?php

namespace Tests\Feature;

use App\Http\Controllers\Users\Football\FootballSyncController;
use Illuminate\Support\Env;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SportsProviderConfigurationTest extends TestCase
{
    #[TestWith(['Football'])]
    #[TestWith(['Tennis'])]
    #[TestWith(['Basketball'])]
    #[TestWith(['Cricket'])]
    #[TestWith(['IceHockey'])]
    #[TestWith(['AmericanFootball'])]
    #[TestWith(['Baseball'])]
    public function test_sports_controllers_use_configured_keys_when_runtime_environment_is_absent(string $sport): void
    {
        $repository = Env::getRepository();
        $originalBetfair = $repository->get('Betfair_API_KEY');
        $originalSports = $repository->get('SPORTS_API_PRO_KEY');
        $repository->clear('Betfair_API_KEY');
        $repository->clear('SPORTS_API_PRO_KEY');
        config(['sports_providers.betfair_key' => 'test-configured-betfair', 'sports_providers.sports_api_pro_key' => 'test-configured-sports']);
        try {
            $class = 'App\\Http\\Controllers\\Users\\'.$sport.'\\'.$sport.'SyncController';
            $controller = app($class);

            $this->assertSame('test-configured-betfair', $controller->getBetferKeys);
            $this->assertSame('test-configured-sports', $controller->getsportsAPIProKeys);
        } finally {
            if ($originalBetfair !== null) {
                $repository->set('Betfair_API_KEY', $originalBetfair);
            }
            if ($originalSports !== null) {
                $repository->set('SPORTS_API_PRO_KEY', $originalSports);
            }
        }
    }

    public function test_missing_keys_remain_empty_strings_instead_of_throwing_a_constructor_type_error(): void
    {
        config(['sports_providers.betfair_key' => null, 'sports_providers.sports_api_pro_key' => null]);

        $controller = app(FootballSyncController::class);

        $this->assertSame('', $controller->getBetferKeys);
        $this->assertSame('', $controller->getsportsAPIProKeys);
    }
}
