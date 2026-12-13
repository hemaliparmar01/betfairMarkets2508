<?php

namespace App\Models;

use Database\Factories\MatchResultMappingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MatchResultMapping extends Model
{
    /** @use HasFactory<MatchResultMappingFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['kickoff_at' => 'immutable_datetime', 'last_checked_at' => 'immutable_datetime', 'result' => 'array'];
    }
}
