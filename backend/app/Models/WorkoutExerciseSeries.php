<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkoutExerciseSeries extends Model
{
	use HasFactory;

	protected $table = 'workout_exercise_series';

	protected $fillable = [
		'workout_exercise_id',
		'order',
		'repetitions',
		'weight',
		'rest_time',
		'rir',
		'type',
		'advanced_technique',
		'technique_blocks',
		'cadence',
		'duration',
		'notes',
	];

	protected $casts = [
		'weight' => 'decimal:2',
		// Lista ordenada de `{weight, repetitions}` — as mini-séries internas de
		// uma técnica avançada (Cluster Set, Muscle Round, Drop Set...).
		'technique_blocks' => 'array',
	];

	public function workoutExercise(): BelongsTo
	{
		return $this->belongsTo(WorkoutExercise::class);
	}
}
