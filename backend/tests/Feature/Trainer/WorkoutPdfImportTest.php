<?php

namespace Tests\Feature\Trainer;

use App\Models\Exercise;
use App\Models\MuscleGroup;
use App\Models\StudentProfile;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutExerciseSeries;
use App\Support\WorkoutPdf\ExerciseMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class WorkoutPdfImportTest extends TestCase
{
	use RefreshDatabase;

	private User $trainer;
	private StudentProfile $profile;

	protected function setUp(): void
	{
		parent::setUp();

		$this->trainer = User::factory()->create(['role' => 'trainer']);

		$this->profile = StudentProfile::create([
			'user_id' => User::factory()->create(['role' => 'student'])->id,
			'trainer_id' => $this->trainer->id,
			'cpf' => fake()->unique()->numerify('###.###.###-##'),
		]);

		foreach (['Peito', 'Costas', 'Pernas', 'Ombros', 'Bíceps', 'Tríceps', 'Glúteos', 'Panturrilhas', 'Abdômen', 'Corpo Inteiro'] as $name) {
			MuscleGroup::create(['name' => $name]);
		}
	}

	private function group(string $name): MuscleGroup
	{
		return MuscleGroup::where('name', $name)->firstOrFail();
	}

	private function fixture(string $name): UploadedFile
	{
		$path = base_path('tests/Fixtures/workout-pdf/' . $name);

		return new UploadedFile($path, $name, 'application/pdf', null, true);
	}

	// ── Matcher ────────────────────────────────────────────────────────────

	public function test_matcher_links_exact_name_ignoring_case_and_accents(): void
	{
		$exercise = Exercise::create(['muscle_group_id' => $this->group('Pernas')->id, 'name' => 'Mesa flexora']);

		$match = (new ExerciseMatcher())->match('MESA FLEXORA');

		$this->assertSame('matched', $match['status']);
		$this->assertSame($exercise->id, $match['exercise']['id']);
	}

	public function test_matcher_uses_aliases(): void
	{
		$exercise = Exercise::create(['muscle_group_id' => $this->group('Pernas')->id, 'name' => 'Cadeira extensora']);

		$this->assertSame($exercise->id, (new ExerciseMatcher())->match('Extensora')['exercise']['id']);
	}

	public function test_matcher_does_not_link_similar_but_different_exercises(): void
	{
		Exercise::create(['muscle_group_id' => $this->group('Pernas')->id, 'name' => 'Mesa flexora']);
		Exercise::create(['muscle_group_id' => $this->group('Pernas')->id, 'name' => 'Stiff']);

		$matcher = new ExerciseMatcher();

		$this->assertSame('new', $matcher->match('Cadeira Flexora')['status']);
		$this->assertSame('new', $matcher->match('Stiff Halter')['status']);
	}

	public function test_matcher_suggests_muscle_group_by_keyword(): void
	{
		$matcher = new ExerciseMatcher();

		$this->assertSame($this->group('Ombros')->id, $matcher->guessMuscleGroupId('Crucifixo Inverso Voador'));
		$this->assertSame($this->group('Peito')->id, $matcher->guessMuscleGroupId('Crucifixo Cross Over Polia Baixa'));
		$this->assertSame($this->group('Glúteos')->id, $matcher->guessMuscleGroupId('Elevação Pélvica à Barra'));
		$this->assertSame($this->group('Panturrilhas')->id, $matcher->guessMuscleGroupId('Panturrilha Hack'));
		$this->assertSame($this->group('Costas')->id, $matcher->guessMuscleGroupId('Remada T-Bar'));
		$this->assertSame($this->group('Corpo Inteiro')->id, $matcher->guessMuscleGroupId('Burpee'));
	}

	// ── Preview ────────────────────────────────────────────────────────────

	public function test_preview_returns_workouts_with_matches_and_saves_nothing(): void
	{
		Exercise::create(['muscle_group_id' => $this->group('Pernas')->id, 'name' => 'Mesa flexora']);

		$response = $this->actingAs($this->trainer)
			->post('/api/trainer/workouts/import/preview', ['file' => $this->fixture('planilha-02.pdf')], ['Accept' => 'application/json'])
			->assertOk()
			->assertJsonCount(5, 'workouts')
			->assertJsonPath('workouts.0.name', 'Treino A — Lower 1')
			->assertJsonPath('workouts.0.exercises.0.match.status', 'matched')
			->assertJsonPath('workouts.0.exercises.1.match.status', 'new')
			->assertJsonPath('workouts.0.exercises.1.name', 'Stiff Halter');

		$this->assertSame(
			$this->group('Pernas')->id,
			$response->json('workouts.0.exercises.1.match.suggested_muscle_group_id')
		);
		$this->assertSame(0, Workout::count());
		$this->assertSame(1, Exercise::count());
	}

	public function test_preview_rejects_non_pdf(): void
	{
		$this->actingAs($this->trainer)
			->post('/api/trainer/workouts/import/preview', [
				'file' => UploadedFile::fake()->create('ficha.txt', 1, 'text/plain'),
			], ['Accept' => 'application/json'])
			->assertStatus(422)
			->assertJsonValidationErrors('file');
	}

	public function test_preview_requires_trainer(): void
	{
		$student = User::factory()->create(['role' => 'student']);

		$this->actingAs($student)
			->post('/api/trainer/workouts/import/preview', ['file' => $this->fixture('planilha-02.pdf')], ['Accept' => 'application/json'])
			->assertForbidden();
	}

	// ── Confirm ────────────────────────────────────────────────────────────

	public function test_full_flow_preview_then_confirm_creates_workouts_and_exercises(): void
	{
		$preview = $this->actingAs($this->trainer)
			->post('/api/trainer/workouts/import/preview', ['file' => $this->fixture('planilha-03.pdf')], ['Accept' => 'application/json'])
			->assertOk()
			->json();

		$workouts = array_map(fn ($workout) => [
			'name' => $workout['name'],
			'description' => $workout['description'],
			'exercises' => array_map(fn ($exercise) => [
				'exercise_id' => $exercise['match']['exercise']['id'] ?? null,
				'new_exercise' => $exercise['match']['status'] === 'new'
					? ['name' => $exercise['name'], 'muscle_group_id' => $exercise['match']['suggested_muscle_group_id']]
					: null,
				'notes' => $exercise['notes'],
				'series' => $exercise['series'],
			], $workout['exercises']),
		], $preview['workouts']);

		$response = $this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts/import/confirm', [
				'student_profile_id' => $this->profile->id,
				'start_date' => '2026-12-01',
				'workouts' => $workouts,
			])
			->assertCreated()
			->assertJsonPath('message', '5 treinos importados com sucesso');

		$this->assertSame(5, Workout::count());

		// "Extensora" e "Elevação Lateral Halter Sentado"... repetem entre treinos
		// e só podem ser criados uma vez.
		$this->assertSame(1, Exercise::where('name', 'Extensora')->count());
		$this->assertSame(Exercise::count(), $response->json('created_exercises'));

		$abs = Exercise::where('name', 'Abdominal Infra Espaldar')->sole();
		$this->assertSame($this->group('Abdômen')->id, $abs->muscle_group_id);

		$muscleRound = WorkoutExerciseSeries::where('advanced_technique', 'Muscle Round')->first();
		$this->assertSame('6x6x6x6x6x6', $muscleRound->repetitions);
		$this->assertCount(6, $muscleRound->technique_blocks);

		$workoutA = Workout::with('workoutExercises.series', 'muscleGroups')->where('name', 'Treino A — Push · Tensional')->sole();
		$this->assertSame($this->trainer->id, $workoutA->trainer_id);
		$this->assertCount(6, $workoutA->workoutExercises);
		$this->assertSame([1, 2, 3, 4, 5, 6], $workoutA->workoutExercises->sortBy('order')->pluck('order')->all());
		$this->assertNotEmpty($workoutA->muscleGroups);
	}

	private function minimalImport(array $overrides = []): array
	{
		return array_merge([
			'student_profile_id' => $this->profile->id,
			'start_date' => '2026-12-01',
			'workouts' => [[
				'name' => 'Treino A importado',
				'exercises' => [[
					'new_exercise' => ['name' => 'Abdutora', 'muscle_group_id' => $this->group('Glúteos')->id],
					'series' => [['type' => 'Válida', 'repetitions' => '12']],
				]],
			]],
		], $overrides);
	}

	private function existingWorkout(StudentProfile $profile, string $name, bool $active = true): Workout
	{
		return Workout::create([
			'student_profile_id' => $profile->id,
			'trainer_id' => $profile->trainer_id,
			'created_by' => $profile->trainer_id,
			'name' => $name,
			'start_date' => '2026-01-01',
			'active' => $active,
		]);
	}

	public function test_confirm_deactivates_previous_workouts_and_keeps_only_imported_active(): void
	{
		$old1 = $this->existingWorkout($this->profile, 'Treino antigo A');
		$old2 = $this->existingWorkout($this->profile, 'Treino antigo B');
		$alreadyInactive = $this->existingWorkout($this->profile, 'Treino arquivado', false);

		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts/import/confirm', $this->minimalImport())
			->assertCreated()
			->assertJsonPath('deactivated_workouts', 2);

		$this->assertFalse($old1->fresh()->active);
		$this->assertFalse($old2->fresh()->active);
		$this->assertFalse($alreadyInactive->fresh()->active);
		$this->assertSame(['Treino A importado'], Workout::where('active', true)->pluck('name')->all());
		$this->assertSame(4, Workout::count()); // nada é excluído
	}

	public function test_confirm_does_not_touch_other_students_workouts(): void
	{
		$otherProfile = StudentProfile::create([
			'user_id' => User::factory()->create(['role' => 'student'])->id,
			'trainer_id' => $this->trainer->id,
			'cpf' => fake()->unique()->numerify('###.###.###-##'),
		]);
		$otherWorkout = $this->existingWorkout($otherProfile, 'Treino de outro aluno');

		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts/import/confirm', $this->minimalImport())
			->assertCreated();

		$this->assertTrue($otherWorkout->fresh()->active);
	}

	public function test_failed_import_keeps_previous_workouts_active(): void
	{
		$old = $this->existingWorkout($this->profile, 'Treino antigo A');

		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts/import/confirm', $this->minimalImport([
				'workouts' => [[
					'name' => 'Treino A',
					'exercises' => [[
						'new_exercise' => ['name' => 'Abdutora', 'muscle_group_id' => $this->group('Glúteos')->id],
						'series' => [['type' => 'Válida', 'advanced_technique' => 'Inexistente']],
					]],
				]],
			]))
			->assertStatus(422);

		$this->assertTrue($old->fresh()->active);
	}

	public function test_confirm_accepts_rest_pause(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts/import/confirm', [
				'student_profile_id' => $this->profile->id,
				'start_date' => '2026-12-01',
				'workouts' => [[
					'name' => 'Treino A',
					'exercises' => [[
						'new_exercise' => ['name' => 'Adutora', 'muscle_group_id' => $this->group('Pernas')->id],
						'series' => [[
							'type' => 'Válida',
							'repetitions' => '10x10',
							'rir' => 'FALHA',
							'advanced_technique' => 'Rest Pause',
							'technique_blocks' => [['repetitions' => 10], ['repetitions' => 10]],
						]],
					]],
				]],
			])
			->assertCreated();

		$this->assertSame('Rest Pause', WorkoutExerciseSeries::sole()->advanced_technique);
	}

	public function test_confirm_reuses_existing_exercise_with_same_name_instead_of_duplicating(): void
	{
		$existing = Exercise::create(['muscle_group_id' => $this->group('Pernas')->id, 'name' => 'Stiff halter']);

		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts/import/confirm', [
				'student_profile_id' => $this->profile->id,
				'start_date' => '2026-12-01',
				'workouts' => [[
					'name' => 'Treino A',
					'exercises' => [[
						'new_exercise' => ['name' => 'Stiff Halter', 'muscle_group_id' => $this->group('Pernas')->id],
						'series' => [['type' => 'Válida', 'repetitions' => '8']],
					]],
				]],
			])
			->assertCreated()
			->assertJsonPath('created_exercises', 0);

		$this->assertSame(1, Exercise::count());
		$this->assertSame($existing->id, Workout::sole()->workoutExercises()->sole()->exercise_id);
	}

	public function test_confirm_requires_exercise_or_new_exercise(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts/import/confirm', [
				'student_profile_id' => $this->profile->id,
				'start_date' => '2026-12-01',
				'workouts' => [[
					'name' => 'Treino A',
					'exercises' => [['series' => []]],
				]],
			])
			->assertStatus(422)
			->assertJsonValidationErrors('workouts.0.exercises.0.exercise_id');
	}

	public function test_confirm_rejects_student_of_another_trainer(): void
	{
		$other = StudentProfile::create([
			'user_id' => User::factory()->create(['role' => 'student'])->id,
			'trainer_id' => User::factory()->create(['role' => 'trainer'])->id,
			'cpf' => fake()->unique()->numerify('###.###.###-##'),
		]);

		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts/import/confirm', [
				'student_profile_id' => $other->id,
				'start_date' => '2026-12-01',
				'workouts' => [[
					'name' => 'Treino A',
					'exercises' => [[
						'new_exercise' => ['name' => 'Abdutora', 'muscle_group_id' => $this->group('Glúteos')->id],
					]],
				]],
			])
			->assertStatus(422)
			->assertJsonValidationErrors('student_profile_id');

		$this->assertSame(0, Exercise::count());
	}

	public function test_confirm_is_atomic_when_a_series_is_invalid(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts/import/confirm', [
				'student_profile_id' => $this->profile->id,
				'start_date' => '2026-12-01',
				'workouts' => [
					[
						'name' => 'Treino A',
						'exercises' => [[
							'new_exercise' => ['name' => 'Abdutora', 'muscle_group_id' => $this->group('Glúteos')->id],
							'series' => [['type' => 'Válida', 'repetitions' => '12']],
						]],
					],
					[
						'name' => 'Treino B',
						'exercises' => [[
							'new_exercise' => ['name' => 'Remada T-Bar', 'muscle_group_id' => $this->group('Costas')->id],
							'series' => [['type' => 'Válida', 'advanced_technique' => 'Inexistente']],
						]],
					],
				],
			])
			->assertStatus(422);

		$this->assertSame(0, Workout::count());
		$this->assertSame(0, Exercise::count());
	}
}
