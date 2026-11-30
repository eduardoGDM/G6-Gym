<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\WorkoutCheckinResource;
use App\Models\Workout;
use App\Models\WorkoutCheckin;
use App\Models\WorkoutCheckinExercise;
use App\Models\WorkoutCheckinExerciseSet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkoutCheckinController extends Controller
{
	private const EXERCISES_VALIDATION_RULES = [
		'exercises' => 'nullable|array',
		'exercises.*.exercise_id' => 'required|exists:exercises,id',
		'exercises.*.notes' => 'nullable|string',
		'exercises.*.sets' => 'nullable|array',
		'exercises.*.sets.*.id' => 'nullable|integer',
		'exercises.*.sets.*.set_number' => 'nullable|integer|min:1',
		'exercises.*.sets.*.performed_repetitions' => 'nullable|integer|min:0',
		'exercises.*.sets.*.performed_weight' => 'nullable|numeric|min:0',
		'exercises.*.sets.*.performed_rest_time' => 'nullable|integer|min:0',
		// Sub-cargas da série em blocos (Cluster, Muscle Round, Rest Pause...):
		// o executado em cada bloco. Mesmo teto de blocos da prescrição.
		'exercises.*.sets.*.performed_technique_blocks' => 'nullable|array|max:8',
		'exercises.*.sets.*.performed_technique_blocks.*.weight' => 'nullable|numeric|min:0',
		'exercises.*.sets.*.performed_technique_blocks.*.repetitions' => 'nullable|integer|min:0',
		'exercises.*.sets.*.notes' => 'nullable|string',
	];

	private const CHECKIN_RELATIONS = ['workout', 'exercises.exercise.muscleGroup', 'exercises.sets', 'comments.trainer'];

	private function resolveProfile(Request $request)
	{
		return $request->user()->studentProfile;
	}

	/**
	 * Rede de validação da finalização: toda série registrada precisa de carga
	 * E repetições. Série com os dois vazios é série não feita, e passa.
	 *
	 * Só atua quando o payload traz `completed`: o autosave nunca valida, porque
	 * grava parcial enquanto o aluno preenche no meio do treino.
	 *
	 * A trava principal é no frontend, no botão de marcar série feita. Esta aqui
	 * cobre rascunho local de versão antiga e cliente desatualizado.
	 */
	private function assertCompletedSetsAreComplete(Request $request): void
	{
		if (!$request->boolean('completed')) {
			return;
		}

		// `0` é valor (peso corporal, paralelas), não campo vazio: comparar com
		// null e '' — nunca com falsy.
		$filled = fn ($value) => $value !== null && $value !== '';

		foreach ($request->input('exercises', []) as $exercise) {
			foreach ($exercise['sets'] ?? [] as $set) {
				// Série em blocos: cada bloco registrado precisa dos dois valores.
				foreach ($set['performed_technique_blocks'] ?? [] as $block) {
					if ($filled($block['weight'] ?? null) !== $filled($block['repetitions'] ?? null)) {
						throw ValidationException::withMessages([
							'exercises' => 'Todo bloco registrado precisa de carga e repetições.',
						]);
					}
				}

				$performed = self::resolvePerformedValues($set);
				$hasWeight = $filled($performed['performed_weight']);
				$hasRepetitions = $filled($performed['performed_repetitions']);

				if ($hasWeight === $hasRepetitions) {
					continue;
				}

				throw ValidationException::withMessages([
					'exercises' => 'Toda série registrada precisa de carga e repetições.',
				]);
			}
		}
	}

	/**
	 * Valores executados da série, prontos para gravar.
	 *
	 * Série sem blocos: carga e reps vêm direto do payload.
	 *
	 * Série com sub-cargas (Cluster 4x4x4 → três blocos): os blocos são a
	 * fonte da verdade, e carga/reps da série viram o RESUMO deles — a maior
	 * carga e a soma das reps (100×4 · 100×4 · 90×4 → 100 kg × 12). É esse
	 * resumo que histórico, evolução, recordes e dashboard leem; o volume real,
	 * bloco a bloco, sai de WorkoutCheckinExerciseSet::performedVolume().
	 *
	 * @return array{performed_weight: mixed, performed_repetitions: mixed, performed_technique_blocks: ?array}
	 */
	private static function resolvePerformedValues(array $set): array
	{
		$filled = fn ($value) => $value !== null && $value !== '';

		$blocks = collect($set['performed_technique_blocks'] ?? [])
			->filter(fn ($block) => is_array($block))
			->map(fn ($block) => [
				'weight' => $filled($block['weight'] ?? null) ? (float) $block['weight'] : null,
				'repetitions' => $filled($block['repetitions'] ?? null) ? (int) $block['repetitions'] : null,
			])
			->values();

		// Nenhum bloco com valor = série sem sub-cargas registradas.
		if ($blocks->every(fn ($block) => $block['weight'] === null && $block['repetitions'] === null)) {
			return [
				'performed_weight' => $set['performed_weight'] ?? null,
				'performed_repetitions' => $set['performed_repetitions'] ?? null,
				'performed_technique_blocks' => null,
			];
		}

		$weights = $blocks->pluck('weight')->filter(fn ($weight) => $weight !== null);
		$repetitions = $blocks->pluck('repetitions')->filter(fn ($reps) => $reps !== null);

		return [
			'performed_weight' => $weights->isEmpty() ? null : $weights->max(),
			'performed_repetitions' => $repetitions->isEmpty() ? null : $repetitions->sum(),
			'performed_technique_blocks' => $blocks->all(),
		];
	}

	public function index(Request $request)
	{
		$profile = $this->resolveProfile($request);

		if (!$profile) {
			return response()->json([
				'message' => 'Perfil de student não encontrado'
			], 404);
		}

		$search = $request->input('search');
		$perPage = (int) $request->input('per_page', 10);
		$searchDate = $search ? $this->parseSearchDate($search) : null;

		$checkins = WorkoutCheckin::with('workout')
			->withCount('exercises')
			->where('student_profile_id', $profile->id)
			->when($search, function ($query) use ($searchDate) {
				if ($searchDate) {
					$query->whereDate('performed_at', $searchDate);
				} else {
					$query->whereRaw('1 = 0');
				}
			})
			->orderBy('performed_at', 'desc')
			->orderBy('created_at', 'desc')
			->paginate($perPage);

		return WorkoutCheckinResource::collection($checkins);
	}

	/**
	 * Aceita a data pesquisada em DD/MM/YYYY ou YYYY-MM-DD e normaliza para Y-m-d.
	 * Retorna null quando o formato informado não corresponde a nenhum dos dois.
	 */
	private function parseSearchDate(string $search): ?string
	{
		$search = trim($search);

		foreach (['d/m/Y', 'Y-m-d'] as $format) {
			$date = \DateTime::createFromFormat($format, $search);

			if ($date && $date->format($format) === $search) {
				return $date->format('Y-m-d');
			}
		}

		return null;
	}

	public function byDate(Request $request)
	{
		$profile = $this->resolveProfile($request);

		if (!$profile) {
			return response()->json([
				'message' => 'Perfil de student não encontrado'
			], 404);
		}

		$request->validate([
			'date' => 'required|date',
		]);

		$checkin = WorkoutCheckin::with(self::CHECKIN_RELATIONS)
			->where('student_profile_id', $profile->id)
			->where('performed_at', $request->query('date'))
			->first();

		if (!$checkin) {
			return response()->json([
				'message' => 'Nenhum check-in encontrado para esta data'
			], 404);
		}

		return new WorkoutCheckinResource($checkin);
	}

	/**
	 * Treino iniciado e não finalizado, para o destaque em "Meus treinos" e a
	 * modal de retomada ao entrar no sistema.
	 *
	 * Só olha hoje e ontem: um treino abandonado semanas atrás não deve ficar
	 * perseguindo o aluno em todo login.
	 */
	public function pending(Request $request)
	{
		$profile = $this->resolveProfile($request);

		if (!$profile) {
			return response()->json([
				'message' => 'Perfil de student não encontrado'
			], 404);
		}

		$checkin = WorkoutCheckin::with('workout')
			->where('student_profile_id', $profile->id)
			->whereNull('completed_at')
			->whereDate('performed_at', '>=', now()->subDay()->toDateString())
			->orderBy('performed_at', 'desc')
			->orderBy('created_at', 'desc')
			->first();

		return response()->json([
			'pending' => (bool) $checkin,
			'checkin' => $checkin ? new WorkoutCheckinResource($checkin) : null,
		]);
	}

	public function show(Request $request, $id)
	{
		$profile = $this->resolveProfile($request);

		if (!$profile) {
			return response()->json([
				'message' => 'Perfil de student não encontrado'
			], 404);
		}

		$checkin = WorkoutCheckin::with(self::CHECKIN_RELATIONS)
			->where('student_profile_id', $profile->id)
			->where('id', $id)
			->first();

		if (!$checkin) {
			return response()->json([
				'message' => 'Check-in não encontrado'
			], 404);
		}

		return new WorkoutCheckinResource($checkin);
	}

	public function store(Request $request)
	{
		$profile = $this->resolveProfile($request);

		if (!$profile) {
			return response()->json([
				'message' => 'Perfil de student não encontrado'
			], 404);
		}

		$request->validate(array_merge([
			'workout_id' => 'required|exists:workouts,id',
			'performed_at' => 'required|date|before_or_equal:today',
			'completed' => 'nullable|boolean',
			'notes' => 'nullable|string',
		], self::EXERCISES_VALIDATION_RULES));

		$this->assertCompletedSetsAreComplete($request);

		$workout = Workout::with('workoutExercises.series')
			->where('student_profile_id', $profile->id)
			->where('id', $request->workout_id)
			->where('active', true)
			->first();

		if (!$workout) {
			return response()->json([
				'message' => 'Treino não encontrado ou não está ativo'
			], 404);
		}

		$checkin = DB::transaction(function () use ($request, $profile, $workout) {
			$checkin = WorkoutCheckin::create([
				'student_profile_id' => $profile->id,
				'workout_id' => $request->workout_id,
				'performed_at' => $request->performed_at,
				// O autosave não envia `completed`: o check-in fica em
				// andamento até o aluno finalizar o treino.
				'completed_at' => $request->boolean('completed') ? now() : null,
				'notes' => $request->notes,
			]);

			$workoutExercisesByExerciseId = $workout->workoutExercises->keyBy('exercise_id');

			foreach ($request->input('exercises', []) as $exercise) {
				$this->createCheckinExercise($checkin, $workoutExercisesByExerciseId, $exercise);
			}

			return $checkin;
		});

		$checkin->load(self::CHECKIN_RELATIONS);

		return (new WorkoutCheckinResource($checkin))
			->additional(['message' => 'Check-in registrado com sucesso'])
			->response()
			->setStatusCode(201);
	}

	/**
	 * Cria o registro do exercício e espelha as séries prescritas (WorkoutExerciseSeries)
	 * como um snapshot em WorkoutCheckinExerciseSet, preenchendo os valores executados
	 * informados pelo aluno por número de série.
	 */
	private function createCheckinExercise(WorkoutCheckin $checkin, $workoutExercisesByExerciseId, array $exercise): void
	{
		$workoutExercise = $workoutExercisesByExerciseId->get($exercise['exercise_id']);

		if (!$workoutExercise) {
			return;
		}

		$checkinExercise = WorkoutCheckinExercise::create([
			'workout_checkin_id' => $checkin->id,
			'exercise_id' => $exercise['exercise_id'],
			'notes' => $exercise['notes'] ?? null,
		]);

		$performedBySetNumber = collect($exercise['sets'] ?? [])
			->filter(fn ($set) => isset($set['set_number']))
			->keyBy('set_number');

		foreach ($workoutExercise->series as $series) {
			$performed = $performedBySetNumber->get($series->order);
			$values = self::resolvePerformedValues($performed ?? []);

			WorkoutCheckinExerciseSet::create([
				'workout_checkin_exercise_id' => $checkinExercise->id,
				'set_number' => $series->order,
				'planned_type' => $series->type,
				'planned_repetitions' => $series->repetitions,
				'planned_rir' => $series->rir,
				'performed_repetitions' => $values['performed_repetitions'],
				'planned_weight' => $series->weight,
				'performed_weight' => $values['performed_weight'],
				'planned_rest_time' => $series->rest_time,
				'performed_rest_time' => $performed['performed_rest_time'] ?? null,
				'planned_cadence' => $series->cadence,
				'planned_advanced_technique' => $series->advanced_technique,
				'planned_technique_blocks' => $series->technique_blocks,
				'performed_technique_blocks' => $values['performed_technique_blocks'],
				'notes' => $performed['notes'] ?? null,
			]);
		}
	}

	public function update(Request $request, $id)
	{
		$profile = $this->resolveProfile($request);

		if (!$profile) {
			return response()->json([
				'message' => 'Perfil de student não encontrado'
			], 404);
		}

		$checkin = WorkoutCheckin::where('student_profile_id', $profile->id)
			->where('id', $id)
			->first();

		if (!$checkin) {
			return response()->json([
				'message' => 'Check-in não encontrado'
			], 404);
		}

		$request->validate(array_merge([
			'performed_at' => 'sometimes|date|before_or_equal:today',
			'completed' => 'nullable|boolean',
			'notes' => 'nullable|string',
		], self::EXERCISES_VALIDATION_RULES));

		$this->assertCompletedSetsAreComplete($request);

		DB::transaction(function () use ($request, $checkin) {
			$checkin->update($request->only([
				'performed_at',
				'notes',
			]));

			// `completed` ausente mantém o estado atual: o autosave não envia o
			// campo e não pode reabrir um treino que o aluno já finalizou.
			if ($request->has('completed')) {
				$checkin->update([
					'completed_at' => $request->boolean('completed')
						? ($checkin->completed_at ?? now())
						: null,
				]);
			}

			if ($request->has('exercises')) {
				foreach ($request->input('exercises', []) as $exercise) {
					$this->updateCheckinExercise($checkin, $exercise);
				}
			}
		});

		$checkin->load(self::CHECKIN_RELATIONS);

		return (new WorkoutCheckinResource($checkin))
			->additional(['message' => 'Check-in atualizado com sucesso']);
	}

	/**
	 * Atualiza apenas os valores executados (performed_*, notes) do exercício e
	 * de cada série já existentes. O snapshot original (planned_* e quantidade de séries),
	 * criado no momento do check-in, nunca é recalculado a partir do treino atual.
	 */
	private function updateCheckinExercise(WorkoutCheckin $checkin, array $exercise): void
	{
		$checkinExercise = $checkin->exercises()
			->where('exercise_id', $exercise['exercise_id'])
			->first();

		if (!$checkinExercise) {
			return;
		}

		$checkinExercise->update([
			'notes' => $exercise['notes'] ?? null,
		]);

		foreach ($exercise['sets'] ?? [] as $setInput) {
			$setQuery = $checkinExercise->sets();

			$set = isset($setInput['id'])
				? $setQuery->where('id', $setInput['id'])->first()
				: null;

			if (!$set && isset($setInput['set_number'])) {
				$set = $checkinExercise->sets()->where('set_number', $setInput['set_number'])->first();
			}

			if (!$set) {
				continue;
			}

			$values = self::resolvePerformedValues($setInput);

			$set->update([
				'performed_repetitions' => $values['performed_repetitions'],
				'performed_weight' => $values['performed_weight'],
				'performed_technique_blocks' => $values['performed_technique_blocks'],
				'performed_rest_time' => $setInput['performed_rest_time'] ?? null,
				'notes' => $setInput['notes'] ?? null,
			]);
		}
	}

	/**
	 * Exclusão definitiva do check-in do próprio aluno.
	 *
	 * Os exercícios (workout_checkin_exercises) e as séries (workout_checkin_exercise_sets)
	 * saem junto por cascadeOnDelete declarado nas migrations — não há soft delete,
	 * o registro não é recuperável.
	 *
	 * O escopo por student_profile_id é o que impede um aluno excluir o check-in de outro.
	 */
	public function destroy(Request $request, $id)
	{
		$profile = $this->resolveProfile($request);

		if (!$profile) {
			return response()->json([
				'message' => 'Perfil de student não encontrado'
			], 404);
		}

		$checkin = WorkoutCheckin::where('student_profile_id', $profile->id)
			->where('id', $id)
			->first();

		if (!$checkin) {
			return response()->json([
				'message' => 'Check-in não encontrado'
			], 404);
		}

		$checkin->delete();

		return response()->json([
			'message' => 'Check-in removido com sucesso'
		]);
	}
}
