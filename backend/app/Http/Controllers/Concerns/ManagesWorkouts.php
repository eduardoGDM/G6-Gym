<?php

namespace App\Http\Controllers\Concerns;

use App\Models\StudentProfile;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutExercise;
use App\Models\WorkoutExerciseSeries;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * Regras de montagem de treino compartilhadas entre o personal
 * (Api/Trainer/WorkoutController) e o aluno com permissão de autogestão
 * (Api/Student/ManagedWorkoutController).
 *
 * Aqui fica apenas o que é igual para os dois papéis: validação de exercícios
 * e séries, gravação dos exercícios e geração da planilha. O escopo de acesso
 * (quais treinos cada um enxerga) continua em cada controller.
 */
trait ManagesWorkouts
{
	protected const WORKOUT_RELATIONS = [
		'studentProfile.user',
		'trainer',
		'muscleGroups',
		'workoutExercises.exercise.muscleGroup',
		'workoutExercises.series',
	];

	/**
	 * Teto de blocos internos por série. Oito cobre com folga o catálogo de
	 * técnicas (o Muscle Round, a mais longa, são 6 mini-séries) e impede que um
	 * payload despeje uma lista infinita dentro do JSON.
	 */
	public const MAX_TECHNIQUE_BLOCKS = 8;

	protected const EXERCISES_VALIDATION_RULES = [
		'muscle_groups' => 'nullable|array',
		'muscle_groups.*' => 'integer|exists:muscle_groups,id',
		'exercises' => 'nullable|array',
		'exercises.*.exercise_id' => 'required|exists:exercises,id',
		'exercises.*.order' => 'required|integer|min:1',
		'exercises.*.notes' => 'nullable|string',
		'exercises.*.series' => 'nullable|array',
		'exercises.*.series.*.order' => 'required|integer|min:1',
		'exercises.*.series.*.repetitions' => ['nullable', 'string', 'regex:/^(\d+(-\d+)?|\d+(x\d+)+)$/'],
		'exercises.*.series.*.weight' => 'nullable|numeric|min:0',
		'exercises.*.series.*.rest_time' => 'nullable|integer|min:0',
		'exercises.*.series.*.rir' => 'nullable|in:0,1,2,3,4,FALHA',
		'exercises.*.series.*.type' => 'required|in:Aquecimento,Reconhecimento,Válida',
		'exercises.*.series.*.advanced_technique' => 'nullable|in:Drop Set,Muscle Round,Parciais,Backoff Set,Cluster Set,Rest Pause',
		// Blocos internos da técnica avançada: as mini-séries de um Cluster Set ou
		// Muscle Round, cada uma com carga e reps próprias. Teto de 8 porque
		// nenhuma técnica do catálogo passa disso (o Muscle Round, a maior, são 6).
		'exercises.*.series.*.technique_blocks' => 'nullable|array|max:' . self::MAX_TECHNIQUE_BLOCKS,
		'exercises.*.series.*.technique_blocks.*.weight' => 'nullable|numeric|min:0',
		'exercises.*.series.*.technique_blocks.*.repetitions' => 'nullable|integer|min:1',
		'exercises.*.series.*.cadence' => 'nullable|string|max:50',
		'exercises.*.series.*.duration' => 'nullable|integer|min:0',
		'exercises.*.series.*.notes' => 'nullable|string',
	];

	protected const SERIES_VALIDATION_MESSAGES = [
		'exercises.*.series.*.repetitions.regex' => 'Use um número (ex.: 8), uma faixa (ex.: 7-12) ou valores por série (ex.: 6x6x6x6).',
		'exercises.*.series.*.rir.in' => 'RIR inválido.',
		'exercises.*.series.*.type.required' => 'Selecione o tipo da série.',
		'exercises.*.series.*.type.in' => 'Tipo de série inválido.',
		'exercises.*.series.*.advanced_technique.in' => 'Técnica avançada inválida.',
		'exercises.*.series.*.technique_blocks.max' => 'Uma técnica avançada aceita no máximo ' . self::MAX_TECHNIQUE_BLOCKS . ' blocos.',
		'exercises.*.series.*.technique_blocks.*.weight.numeric' => 'Informe uma carga válida para o bloco.',
		'exercises.*.series.*.technique_blocks.*.repetitions.integer' => 'As repetições do bloco devem ser um número inteiro.',
		'exercises.*.series.*.technique_blocks.*.repetitions.min' => 'As repetições do bloco devem ser no mínimo 1.',
	];

	protected function syncExercises(Workout $workout, array $exercises): void
	{
		foreach ($exercises as $item) {
			$workoutExercise = WorkoutExercise::create([
				'workout_id' => $workout->id,
				'exercise_id' => $item['exercise_id'],
				'order' => $item['order'],
				'notes' => $item['notes'] ?? null,
			]);

			foreach ($item['series'] ?? [] as $series) {
				WorkoutExerciseSeries::create([
					'workout_exercise_id' => $workoutExercise->id,
					'order' => $series['order'],
					'repetitions' => $series['repetitions'] ?? null,
					'weight' => $series['weight'] ?? null,
					'rest_time' => $series['rest_time'] ?? null,
					'rir' => $series['rir'] ?? null,
					'type' => $series['type'] ?? 'Válida',
					'advanced_technique' => $series['advanced_technique'] ?? null,
					'technique_blocks' => self::normalizeTechniqueBlocks($series['technique_blocks'] ?? null),
					'cadence' => $series['cadence'] ?? null,
					'duration' => $series['duration'] ?? null,
					'notes' => $series['notes'] ?? null,
				]);
			}
		}
	}

	/**
	 * Normaliza os blocos da técnica avançada antes de gravar.
	 *
	 * O formulário manda uma linha por bloco, e linha em branco é ruído de quem
	 * clicou em "adicionar" e desistiu: bloco sem carga E sem repetições é
	 * descartado. Sobrando nada, grava `null` em vez de `[]` — "não tem blocos" e
	 * "tem uma lista vazia" devem ser o mesmo estado no banco.
	 *
	 * `array_values` reindexa: a ordem do array é a ordem de execução, então ela
	 * não pode ter buracos deixados pelos descartes.
	 */
	protected static function normalizeTechniqueBlocks($blocks): ?array
	{
		if (!is_array($blocks)) {
			return null;
		}

		$normalized = array_values(array_filter(array_map(function ($block) {
			if (!is_array($block)) {
				return null;
			}

			$weight = $block['weight'] ?? null;
			$repetitions = $block['repetitions'] ?? null;

			$hasWeight = $weight !== null && $weight !== '';
			$hasRepetitions = $repetitions !== null && $repetitions !== '';

			if (!$hasWeight && !$hasRepetitions) {
				return null;
			}

			return [
				'weight' => $hasWeight ? (float) $weight : null,
				'repetitions' => $hasRepetitions ? (int) $repetitions : null,
			];
		}, $blocks)));

		return $normalized ?: null;
	}

	/** Planilha (PDF) com os treinos ativos do aluno vinculados ao personal. */
	protected function workoutSheetDownload(StudentProfile $studentProfile, ?User $trainer): Response
	{
		$workouts = Workout::with([
			'muscleGroups',
			'workoutExercises' => function ($query) {
				$query->orderBy('order');
			},
			'workoutExercises.exercise.muscleGroup',
			'workoutExercises.series',
		])
			->where('student_profile_id', $studentProfile->id)
			->where('trainer_id', $studentProfile->trainer_id)
			->where('active', true)
			->orderBy('name')
			->get();

		$pdf = Pdf::loadView('pdf.workout-sheet', [
			'student' => $studentProfile,
			'workouts' => $workouts,
			'trainer' => $trainer,
			'generatedAt' => now(),
		]);

		$fileName = 'ficha-treino-' . str($studentProfile->user->name)->slug() . '.pdf';

		return $pdf->download($fileName);
	}
}
