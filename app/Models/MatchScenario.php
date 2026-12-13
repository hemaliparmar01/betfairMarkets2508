<?php

namespace App\Models;

use Database\Factories\MatchScenarioFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MatchScenario extends Model
{
    /** @use HasFactory<MatchScenarioFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['kickoff_at' => 'immutable_datetime', 'publish_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime', 'decision' => 'array', 'evidence' => 'array', 'settings_snapshot' => 'array', 'content' => 'array'];
    }
}
