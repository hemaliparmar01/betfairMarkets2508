<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('match_scenarios', function (Blueprint $table): void {
            $table->string('level', 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('match_scenarios')->whereIn('level', ['D1', 'D2'])->exists()) {
            throw new RuntimeException('Cannot narrow the level column while D1/D2 analyses remain; preserve the archive and use a forward fix.');
        }
        Schema::table('match_scenarios', function (Blueprint $table): void {
            $table->string('level', 1)->nullable()->change();
        });
    }
};
