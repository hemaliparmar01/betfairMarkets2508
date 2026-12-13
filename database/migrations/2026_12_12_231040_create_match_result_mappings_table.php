<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_result_mappings', function (Blueprint $table): void {
            $table->id();
            $table->string('sport', 32);
            $table->string('betfair_match_id', 64);
            $table->string('provider', 32)->default('sports-api-pro');
            $table->string('provider_match_id', 64);
            $table->string('method', 24);
            $table->string('home');
            $table->string('away');
            $table->timestamp('kickoff_at');
            $table->json('result')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
            $table->unique(['sport', 'betfair_match_id']);
            $table->unique(['sport', 'provider', 'provider_match_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_result_mappings');
    }
};
