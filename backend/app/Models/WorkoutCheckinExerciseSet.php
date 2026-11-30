<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkoutCheckinExerciseSet extends Model
{
	use HasFactory;

	protected $table = 'workout_checkin_exercise_sets';

	protected $fillable = [
		'workout_checkin_exercise_id',
		'set_number',
		'planned_type',
		'planned_repetitions',
		'planned_rir',
		'performed_repetitions',
		'planned_weight',
		'performed_weight',
		'planned_rest_time',
		'performed_rest_time',
		'planned_cadence',
		'planned_advanced_technique',
		'planned_technique_blocks',
		'performed_technique_blocks',
		'notes',
	];

	protected $casts = [
		'planned_weight' => 'decimal:2',
		'performed_weight' => 'decimal:2',
		'planned_technique_blocks' => 'array',
		// Sub-cargas executadas em cada bloco da técnica: `{weight, repetitions}`.
		'performed_technique_blocks' => 'array',
	];

	public function workoutCheckinExercise(): BelongsTo
	{
		return $this->belongsTo(WorkoutCheckinExercise::class);
	}

	/**
	 * Volume real da série (carga × repetições).
	 *
	 * Com blocos, soma bloco a bloco: num Cluster 100×4 · 100×4 · 90×4 o volume
	 * é 1160, e não "maior carga × total de reps" (1200) — o resumo em
	 * performed_weight/performed_repetitions superestimaria os blocos com drop.
	 *
	 * Nulo quando não há o que medir (série não registrada).
	 */
	public function performedVolume(): ?float
	{
		$blocks = collect($this->performed_technique_blocks ?? [])
			->filter(fn ($block) => isset($block['weight'], $block['repetitions']));

		if ($blocks->isNotEmpty()) {
			return (float) $blocks->sum(fn ($block) => (float) $block['weight'] * (int) $block['repetitions']);
		}

		if ($this->performed_weight === null || $this->performed_repetitions === null) {
			return null;
		}

		return (float) $this->performed_weight * (int) $this->performed_repetitions;
	}
}
