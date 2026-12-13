<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lessons_learned', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('match_scenario_id')->nullable()->constrained('match_scenarios')->nullOnDelete();
            $table->string('sport', 32);
            $table->string('event_id', 64);
            $table->string('stage', 16);
            $table->string('level', 2)->nullable();
            $table->string('home');
            $table->string('away');
            $table->string('league')->nullable();
            $table->timestamp('kickoff_at')->index();
            $table->string('status', 24)->default('awaiting_result');
            $table->boolean('was_correct')->nullable();
            $table->json('analysis_snapshot');
            $table->json('result_snapshot')->nullable();
            $table->json('content')->nullable();
            $table->string('provider', 32)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('failure_code', 64)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['sport', 'event_id']);
            $table->index(['status', 'kickoff_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lessons_learned');
    }
};
