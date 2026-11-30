<?php

namespace Tests\Feature\Student;

use App\Models\Exercise;
use App\Models\MuscleGroup;
use App\Models\StudentProfile;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutCheckinExerciseSet;
use App\Models\WorkoutExercise;
use App\Models\WorkoutExerciseSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sub-cargas no check-in: numa série em blocos (Cluster 4x4x4, Muscle Round...)
 * o aluno registra carga e reps de CADA bloco. A série guarda os blocos e um
 * resumo (maior carga, soma das reps) para o restante do sistema.
 */
class CheckinTechniqueBlocksTest extends TestCase
{
	use RefreshDatabase;

	private User $student;
	private Workout $workout;
	private Exercise $exercise;

	protected function setUp(): void
	{
		parent::setUp();

		$trainer = User::factory()->create(['role' => 'trainer']);
		$this->student = User::factory()->create(['role' => 'student']);
		$profile = StudentProfile::create([
			'user_id' => $this->student->id,
			'trainer_id' => $trainer->id,
			'cpf' => fake()->unique()->numerify('###########'),
		]);

		$this->exercise = Exercise::create([
			'muscle_group_id' => MuscleGroup::create(['name' => 'Pernas'])->id,
			'name' => 'Mesa flexora',
		]);

		$this->workout = Workout::create([
			'student_profile_id' => $profile->id,
			'trainer_id' => $trainer->id,
			'name' => 'Treino A',
			'start_date' => now(),
			'active' => true,
		]);

		$workoutExercise = WorkoutExercise::create([
			'workout_id' => $this->workout->id,
			'exercise_id' => $this->exercise->id,
			'order' => 1,
		]);

		// Série 1: comum. Série 2: Cluster 4x4x4 (três blocos de 4).
		WorkoutExerciseSeries::create([
			'workout_exercise_id' => $workoutExercise->id,
			'order' => 1,
			'type' => 'Aquecimento',
			'repetitions' => '10',
		]);
		WorkoutExerciseSeries::create([
			'workout_exercise_id' => $workoutExercise->id,
			'order' => 2,
			'type' => 'Válida',
			'repetitions' => '4x4x4',
			'advanced_technique' => 'Cluster Set',
			'technique_blocks' => [
				['weight' => null, 'repetitions' => 4],
				['weight' => null, 'repetitions' => 4],
				['weight' => null, 'repetitions' => 4],
			],
		]);
	}

	private function payload(array $clusterSet, array $extra = []): array
	{
		return array_merge([
			'workout_id' => $this->workout->id,
			'performed_at' => now()->toDateString(),
			'exercises' => [[
				'exercise_id' => $this->exercise->id,
				'sets' => [
					['set_number' => 1, 'performed_weight' => 20, 'performed_repetitions' => 10],
					array_merge(['set_number' => 2], $clusterSet),
				],
			]],
		], $extra);
	}

	private function clusterSet(): WorkoutCheckinExerciseSet
	{
		return WorkoutCheckinExerciseSet::where('set_number', 2)->sole();
	}

	public function test_stores_sub_loads_per_block_and_summarizes_the_set(): void
	{
		$response = $this->actingAs($this->student)
			->postJson('/api/student/checkins', $this->payload([
				'performed_technique_blocks' => [
					['weight' => 100, 'repetitions' => 4],
					['weight' => 100, 'repetitions' => 4],
					['weight' => 90, 'repetitions' => 4],
				],
			], ['completed' => true]))
			->assertCreated();

		$set = $this->clusterSet();

		$this->assertEquals([
			['weight' => 100.0, 'repetitions' => 4],
			['weight' => 100.0, 'repetitions' => 4],
			['weight' => 90.0, 'repetitions' => 4],
		], $set->performed_technique_blocks);
		$this->assertSame('100.00', $set->performed_weight);   // maior carga
		$this->assertSame(12, (int) $set->performed_repetitions); // soma das reps
		$this->assertSame(1160.0, $set->performedVolume());   // real, bloco a bloco

		$sets = collect($response->json('data.exercises.0.sets'));
		$this->assertCount(3, $sets->firstWhere('set_number', 2)['performed_technique_blocks']);
	}

	public function test_set_without_blocks_keeps_working_as_before(): void
	{
		$this->actingAs($this->student)
			->postJson('/api/student/checkins', $this->payload([
				'performed_weight' => 95,
				'performed_repetitions' => 12,
			]))
			->assertCreated();

		$set = $this->clusterSet();
		$this->assertNull($set->performed_technique_blocks);
		$this->assertSame('95.00', $set->performed_weight);
		$this->assertSame(1140.0, $set->performedVolume());
	}

	public function test_update_replaces_sub_loads_and_recomputes_summary(): void
	{
		$id = $this->actingAs($this->student)
			->postJson('/api/student/checkins', $this->payload([
				'performed_technique_blocks' => [
					['weight' => 80, 'repetitions' => 4],
					['weight' => 80, 'repetitions' => 4],
					['weight' => 80, 'repetitions' => 4],
				],
			]))
			->json('data.id');

		$this->actingAs($this->student)
			->putJson("/api/student/checkins/{$id}", [
				'exercises' => [[
					'exercise_id' => $this->exercise->id,
					'sets' => [[
						'set_number' => 2,
						'performed_technique_blocks' => [
							['weight' => 85, 'repetitions' => 4],
							['weight' => 82.5, 'repetitions' => 4],
							['weight' => 80, 'repetitions' => 3],
						],
					]],
				]],
			])
			->assertOk();

		$set = $this->clusterSet();
		$this->assertSame('85.00', $set->performed_weight);
		$this->assertSame(11, (int) $set->performed_repetitions);
		$this->assertSame(82.5, $set->performed_technique_blocks[1]['weight']);
	}

	public function test_empty_blocks_mean_set_not_done(): void
	{
		$this->actingAs($this->student)
			->postJson('/api/student/checkins', $this->payload([
				'performed_technique_blocks' => [
					['weight' => null, 'repetitions' => null],
					['weight' => '', 'repetitions' => ''],
				],
			], ['completed' => true]))
			->assertCreated();

		$set = $this->clusterSet();
		$this->assertNull($set->performed_technique_blocks);
		$this->assertNull($set->performed_weight);
		$this->assertNull($set->performedVolume());
	}

	public function test_finalizing_rejects_block_with_weight_but_no_repetitions(): void
	{
		$this->actingAs($this->student)
			->postJson('/api/student/checkins', $this->payload([
				'performed_technique_blocks' => [
					['weight' => 100, 'repetitions' => 4],
					['weight' => 100, 'repetitions' => null],
				],
			], ['completed' => true]))
			->assertStatus(422)
			->assertJsonValidationErrors('exercises');
	}

	public function test_rejects_more_than_eight_blocks(): void
	{
		$this->actingAs($this->student)
			->postJson('/api/student/checkins', $this->payload([
				'performed_technique_blocks' => array_fill(0, 9, ['weight' => 50, 'repetitions' => 4]),
			]))
			->assertStatus(422);
	}

	public function test_history_exposes_sub_loads_and_real_volume(): void
	{
		$this->actingAs($this->student)
			->postJson('/api/student/checkins', $this->payload([
				'performed_technique_blocks' => [
					['weight' => 100, 'repetitions' => 4],
					['weight' => 100, 'repetitions' => 4],
					['weight' => 90, 'repetitions' => 4],
				],
			], ['completed' => true]))
			->assertCreated();

		$entry = $this->actingAs($this->student)
			->getJson("/api/student/exercises/{$this->exercise->id}/history")
			->assertOk()
			->json('data.0');

		$cluster = collect($entry['sets'])->firstWhere('set_number', 2);
		$this->assertCount(3, $cluster['performed_technique_blocks']);
		$this->assertEquals(1160, $cluster['volume']);
		$this->assertEquals(200 + 1160, $entry['total_volume']); // 20×10 + cluster
	}
}
