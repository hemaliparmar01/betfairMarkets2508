<?php

namespace Database\Seeders;

use App\Models\MatchScenarioSetting;
use Illuminate\Database\Seeder;

class MatchScenarioSettingSeeder extends Seeder
{
    public function run(): void
    {
        MatchScenarioSetting::current();
    }
}
