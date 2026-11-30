<?php

namespace Tests\Feature\Trainer;

use App\Models\Exercise;
use App\Models\MuscleGroup;
use App\Models\StudentProfile;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutExerciseSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Blocos internos da técnica avançada (Cluster Set, Muscle Round...): a série
 * guarda uma lista de até 8 mini-séries, cada uma com carga e repetições
 * próprias, em vez de uma única carga.
 */
class WorkoutTechniqueBlocksTest extends TestCase
{
	use RefreshDatabase;

	private User $trainer;
	private StudentProfile $profile;
	private Exercise $exercise;

	protected function setUp(): void
	{
		parent::setUp();

		$this->trainer = User::factory()->create(['role' => 'trainer']);

		$this->profile = StudentProfile::create([
			'user_id' => User::factory()->create(['role' => 'student'])->id,
			'trainer_id' => $this->trainer->id,
			'cpf' => fake()->unique()->numerify('###.###.###-##'),
		]);

		$muscleGroup = MuscleGroup::create(['name' => 'Peito']);
		$this->exercise = Exercise::create([
			'muscle_group_id' => $muscleGroup->id,
			'name' => 'Supino reto',
		]);
	}

	private function payload(array $seriesOverrides = []): array
	{
		return [
			'student_profile_id' => $this->profile->id,
			'name' => 'Treino A',
			'start_date' => now()->toDateString(),
			'exercises' => [[
				'exercise_id' => $this->exercise->id,
				'order' => 1,
				'series' => [array_merge([
					'order' => 1,
					'type' => 'Válida',
					'advanced_technique' => 'Cluster Set',
				], $seriesOverrides)],
			]],
		];
	}

	private function storedSeries(): WorkoutExerciseSeries
	{
		return WorkoutExerciseSeries::query()->sole();
	}

	public function test_series_stores_up_to_eight_blocks_in_order(): void
	{
		$blocks = [];
		for ($i = 0; $i < 8; $i++) {
			$blocks[] = ['weight' => 100 - ($i * 5), 'repetitions' => 5];
		}

		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload(['technique_blocks' => $blocks]))
			->assertCreated();

		$stored = $this->storedSeries()->technique_blocks;

		$this->assertCount(8, $stored);
		$this->assertEquals(100, $stored[0]['weight']);
		$this->assertEquals(65, $stored[7]['weight']);
		$this->assertSame(5, $stored[0]['repetitions']);
	}

	public function test_more_than_eight_blocks_is_rejected(): void
	{
		$blocks = array_fill(0, 9, ['weight' => 50, 'repetitions' => 5]);

		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload(['technique_blocks' => $blocks]))
			->assertStatus(422)
			->assertJsonValidationErrors(['exercises.0.series.0.technique_blocks']);

		$this->assertDatabaseCount('workouts', 0);
	}

	/**
	 * Linha em branco é ruído de quem clicou em "adicionar bloco" e desistiu:
	 * descartada, e sem buraco no índice das que sobraram.
	 */
	public function test_blank_blocks_are_dropped_and_reindexed(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload([
				'technique_blocks' => [
					['weight' => 80, 'repetitions' => 5],
					['weight' => '', 'repetitions' => ''],
					['weight' => 60, 'repetitions' => 5],
				],
			]))
			->assertCreated();

		$stored = $this->storedSeries()->technique_blocks;

		$this->assertCount(2, $stored);
		$this->assertSame([0, 1], array_keys($stored));
		$this->assertEquals(80, $stored[0]['weight']);
		$this->assertEquals(60, $stored[1]['weight']);
	}

	/** Meia-carga (anilha de 1,25 kg de cada lado) não pode ser arredondada. */
	public function test_fractional_block_weight_is_preserved(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload([
				'technique_blocks' => [['weight' => 82.5, 'repetitions' => 6]],
			]))
			->assertCreated();

		$this->assertSame(82.5, $this->storedSeries()->technique_blocks[0]['weight']);
	}

	/** Bloco só com carga (sem reps) é legítimo: Drop Set não prescreve reps. */
	public function test_block_with_only_weight_is_kept(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload([
				'technique_blocks' => [['weight' => 40, 'repetitions' => '']],
			]))
			->assertCreated();

		$stored = $this->storedSeries()->technique_blocks;

		$this->assertCount(1, $stored);
		$this->assertEquals(40, $stored[0]['weight']);
		$this->assertNull($stored[0]['repetitions']);
	}

	/** Lista toda em branco grava `null`, nunca `[]`. */
	public function test_fully_blank_list_stores_null(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload([
				'technique_blocks' => [['weight' => '', 'repetitions' => '']],
			]))
			->assertCreated();

		$this->assertNull($this->storedSeries()->technique_blocks);
	}

	public function test_series_without_blocks_stores_null(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload())
			->assertCreated();

		$this->assertNull($this->storedSeries()->technique_blocks);
	}

	/** Negativa não passa: carga é peso, não desconto. */
	public function test_negative_block_weight_is_rejected(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload([
				'technique_blocks' => [['weight' => -10, 'repetitions' => 5]],
			]))
			->assertStatus(422)
			->assertJsonValidationErrors(['exercises.0.series.0.technique_blocks.0.weight']);
	}

	public function test_blocks_survive_an_update(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload([
				'technique_blocks' => [['weight' => 80, 'repetitions' => 5]],
			]))
			->assertCreated();

		$workout = Workout::query()->sole();

		$this->actingAs($this->trainer)
			->putJson("/api/trainer/workouts/{$workout->id}", $this->payload([
				'technique_blocks' => [
					['weight' => 90, 'repetitions' => 4],
					['weight' => 70, 'repetitions' => 4],
				],
			]))
			->assertOk();

		$stored = $this->storedSeries()->technique_blocks;

		$this->assertCount(2, $stored);
		$this->assertEquals(90, $stored[0]['weight']);
	}

	/**
	 * O check-in congela a prescrição do dia. Sem isso, reabrir um treino antigo
	 * mostraria os blocos que o personal prescreveu depois.
	 */
	public function test_checkin_snapshots_the_blocks(): void
	{
		$this->actingAs($this->trainer)
			->postJson('/api/trainer/workouts', $this->payload([
				'technique_blocks' => [
					['weight' => 100, 'repetitions' => 5],
					['weight' => 90, 'repetitions' => 5],
				],
			]))
			->assertCreated();

		$workout = Workout::query()->sole();

		$response = $this->actingAs($this->profile->user)
			->postJson('/api/student/checkins', [
				'workout_id' => $workout->id,
				'performed_at' => now()->toDateString(),
				'exercises' => [[
					'exercise_id' => $this->exercise->id,
					'sets' => [[
						'set_number' => 1,
						'performed_weight' => 100,
						'performed_repetitions' => 5,
					]],
				]],
			])
			->assertCreated();

		$blocks = $response->json('data.exercises.0.sets.0.planned_technique_blocks');

		$this->assertCount(2, $blocks);
		$this->assertEquals(100, $blocks[0]['weight']);
		$this->assertEquals(90, $blocks[1]['weight']);
	}
}
