<?php

namespace App\Models;

use Database\Factories\MatchScenarioLessonFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MatchScenarioLesson extends Model
{
    /** @use HasFactory<MatchScenarioLessonFactory> */
    use HasFactory;

    protected $table = 'lessons_learned';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['kickoff_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime', 'was_correct' => 'boolean',
            'analysis_snapshot' => 'array', 'result_snapshot' => 'array', 'content' => 'array'];
    }
}
