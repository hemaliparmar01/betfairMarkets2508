<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_scenario_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->longText('system_prompt');
            $table->json('rules');
            $table->timestamps();
        });
        Schema::create('match_scenarios', function (Blueprint $table): void {
            $table->id();
            $table->string('sport', 32);
            $table->string('event_id', 64);
            $table->string('stage', 16);
            $table->string('status', 16)->default('pending');
            $table->string('home');
            $table->string('away');
            $table->string('league')->nullable();
            $table->timestamp('kickoff_at')->index();
            $table->timestamp('publish_at')->index();
            $table->timestamp('expires_at')->index();
            $table->string('level', 1)->nullable();
            $table->json('decision')->nullable();
            $table->json('evidence')->nullable();
            $table->json('settings_snapshot')->nullable();
            $table->json('content')->nullable();
            $table->string('provider', 32)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('failure_code', 64)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['sport', 'event_id', 'stage']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_scenarios');
        Schema::dropIfExists('match_scenario_settings');
    }
};
