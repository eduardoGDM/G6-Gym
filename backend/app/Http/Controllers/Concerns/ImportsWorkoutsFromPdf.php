<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Exercise;
use App\Models\StudentProfile;
use App\Models\User;
use App\Models\Workout;
use App\Support\WorkoutPdf\ExerciseMatcher;
use App\Support\WorkoutPdf\LkWorkoutPdfParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Importação de treinos a partir de planilha em PDF (modelo LK), compartilhada
 * entre o personal (Api/Trainer/WorkoutImportController) e o aluno com
 * autogestão (Api/Student/ManagedWorkoutImportController).
 *
 * Fluxo em duas etapas, para que nada seja gravado sem revisão:
 *  - preview: lê o PDF e devolve os treinos com cada exercício vinculado ao
 *    catálogo ou marcado como novo. Não grava nada.
 *  - confirm: grava tudo numa única transação — exercícios novos, treinos,
 *    exercícios do treino e séries. Os treinos que o aluno tinha ativos são
 *    desativados: só a planilha importada fica ativa. Se qualquer parte
 *    falhar, nada fica salvo pela metade.
 *
 * O que muda entre os papéis (de quem é o aluno, quem é o autor) fica em cada
 * controller.
 */
trait ImportsWorkoutsFromPdf
{
	use ManagesWorkouts;

	protected function previewPdf(Request $request, LkWorkoutPdfParser $parser): JsonResponse
	{
		$request->validate([
			'file' => 'required|file|mimes:pdf|max:10240',
		], [
			'file.required' => 'Selecione o arquivo PDF da planilha.',
			'file.mimes' => 'O arquivo precisa ser um PDF.',
			'file.max' => 'O PDF pode ter no máximo 10 MB.',
		]);

		try {
			$result = $parser->parseFile($request->file('file')->getRealPath());
		} catch (Throwable $exception) {
			Log::warning('Falha ao ler PDF de treino', ['error' => $exception->getMessage()]);

			return response()->json([
				'message' => 'Não foi possível ler o PDF. Verifique se o arquivo não está corrompido ou protegido por senha.',
			], 422);
		}

		if ($result['workouts'] === []) {
			return response()->json([
				'message' => 'Nenhum treino foi reconhecido neste PDF. A importação suporta planilhas no modelo "LK Treinamento Personalizado".',
			], 422);
		}

		$matcher = new ExerciseMatcher();

		$workouts = array_map(function (array $workout) use ($matcher) {
			$workout['exercises'] = array_map(
				fn (array $exercise) => array_merge($exercise, ['match' => $matcher->match($exercise['name'])]),
				$workout['exercises']
			);

			return $workout;
		}, $result['workouts']);

		return response()->json([
			'workouts' => $workouts,
			'warnings' => $result['warnings'],
		]);
	}

	/** Regras do payload de confirmação, sem o aluno (cada papel valida o seu). */
	protected static function importRules(): array
	{
		return array_merge([
			'start_date' => 'required|date',
			'end_date' => 'nullable|date|after_or_equal:start_date',
			'workouts' => 'required|array|min:1|max:14',
			'workouts.*.name' => 'required|string|max:255',
			'workouts.*.description' => 'nullable|string',
			'workouts.*.exercises' => 'required|array|min:1',
			'workouts.*.exercises.*.exercise_id' => 'nullable|required_without:workouts.*.exercises.*.new_exercise|integer|exists:exercises,id',
			'workouts.*.exercises.*.new_exercise' => 'nullable|array',
			'workouts.*.exercises.*.new_exercise.name' => 'required_with:workouts.*.exercises.*.new_exercise|string|max:255',
			'workouts.*.exercises.*.new_exercise.muscle_group_id' => 'required_with:workouts.*.exercises.*.new_exercise|integer|exists:muscle_groups,id',
		], self::importSeriesRules());
	}

	protected static function importMessages(): array
	{
		return array_merge([
			'start_date.required' => 'Informe a data de início.',
			'end_date.after_or_equal' => 'A data de término deve ser igual ou posterior à de início.',
			'workouts.required' => 'Nenhum treino para importar.',
			'workouts.*.name.required' => 'Informe o nome do treino.',
			'workouts.*.exercises.required' => 'O treino precisa ter ao menos um exercício.',
			'workouts.*.exercises.*.exercise_id.required_without' => 'Selecione um exercício do catálogo ou cadastre um novo.',
			'workouts.*.exercises.*.new_exercise.name.required_with' => 'Informe o nome do novo exercício.',
			'workouts.*.exercises.*.new_exercise.muscle_group_id.required_with' => 'Selecione o grupo muscular do novo exercício.',
		], self::importSeriesMessages());
	}

	/**
	 * Grava a importação já validada para o aluno informado.
	 *
	 * @param User $author quem fez a importação (vai para `created_by`)
	 */
	protected function persistImport(Request $request, StudentProfile $profile, User $author): JsonResponse
	{
		$matcher = new ExerciseMatcher();
		$createdExercises = 0;
		$deactivatedWorkouts = 0;

		$workouts = DB::transaction(function () use ($request, $profile, $author, $matcher, &$createdExercises, &$deactivatedWorkouts) {
			// A planilha importada substitui a anterior: os treinos ativos do aluno
			// são desativados (não excluídos — histórico e check-ins continuam
			// vinculados). Dentro da transação, para que uma falha não deixe o
			// aluno sem nenhum treino ativo.
			$deactivatedWorkouts = Workout::where('student_profile_id', $profile->id)
				->where('active', true)
				->update(['active' => false]);

			$created = [];

			foreach ($request->input('workouts') as $workoutData) {
				$exercises = [];
				$muscleGroupIds = [];

				foreach (array_values($workoutData['exercises']) as $index => $item) {
					$exercise = $this->resolveImportedExercise($item, $matcher, $createdExercises);
					$muscleGroupIds[] = $exercise->muscle_group_id;

					$exercises[] = [
						'exercise_id' => $exercise->id,
						'order' => $index + 1,
						'notes' => $item['notes'] ?? null,
						'series' => collect($item['series'] ?? [])
							->values()
							->map(fn (array $series, int $position) => array_merge($series, ['order' => $position + 1]))
							->all(),
					];
				}

				$workout = Workout::create([
					'student_profile_id' => $profile->id,
					'trainer_id' => $profile->trainer_id,
					'created_by' => $author->id,
					'name' => $workoutData['name'],
					'description' => $workoutData['description'] ?? null,
					'start_date' => $request->start_date,
					'end_date' => $request->end_date,
					'active' => true,
				]);

				$workout->muscleGroups()->sync(array_values(array_unique($muscleGroupIds)));

				$this->syncExercises($workout, $exercises);

				$created[] = $workout;
			}

			return $created;
		});

		return response()->json([
			'message' => count($workouts) === 1
				? 'Treino importado com sucesso'
				: count($workouts) . ' treinos importados com sucesso',
			'workouts' => collect($workouts)->map->only(['id', 'name'])->values(),
			'created_exercises' => $createdExercises,
			'deactivated_workouts' => $deactivatedWorkouts,
		], 201);
	}

	/**
	 * Exercício do catálogo escolhido na revisão, ou um novo. O novo passa de
	 * novo pelo matcher: se o mesmo nome aparece em dois treinos (ou já foi
	 * cadastrado por outra via), é criado uma única vez.
	 */
	private function resolveImportedExercise(array $item, ExerciseMatcher $matcher, int &$createdExercises): Exercise
	{
		if (!empty($item['exercise_id'])) {
			return Exercise::findOrFail($item['exercise_id']);
		}

		$name = trim($item['new_exercise']['name']);

		$existing = $matcher->find($name);
		if ($existing !== null) {
			return $existing;
		}

		$exercise = Exercise::create([
			'muscle_group_id' => $item['new_exercise']['muscle_group_id'],
			'name' => $name,
		]);

		$matcher->remember($exercise);
		$createdExercises++;

		return $exercise;
	}

	/**
	 * Regras das séries reaproveitadas do cadastro de treino
	 * (ManagesWorkouts), reposicionadas sob `workouts.*`.
	 */
	private static function importSeriesRules(): array
	{
		$rules = [];

		foreach (self::EXERCISES_VALIDATION_RULES as $key => $rule) {
			if (!str_starts_with($key, 'exercises.*.series') && $key !== 'exercises.*.notes') {
				continue; // exercise_id/order/muscle_groups têm regra própria na importação
			}

			$rules['workouts.*.' . $key] = $key === 'exercises.*.series.*.order'
				? 'nullable|integer|min:1' // a ordem é recalculada no servidor
				: $rule;
		}

		return $rules;
	}

	private static function importSeriesMessages(): array
	{
		$messages = [];

		foreach (self::SERIES_VALIDATION_MESSAGES as $key => $message) {
			$messages['workouts.*.' . $key] = $message;
		}

		return $messages;
	}
}
