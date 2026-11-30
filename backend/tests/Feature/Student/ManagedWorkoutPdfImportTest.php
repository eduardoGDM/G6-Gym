<?php

namespace Tests\Feature\Student;

use App\Models\Exercise;
use App\Models\MuscleGroup;
use App\Models\StudentProfile;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Importação de planilha em PDF pelo próprio aluno (autogestão).
 */
class ManagedWorkoutPdfImportTest extends TestCase
{
	use RefreshDatabase;

	private User $trainer;
	private MuscleGroup $legs;

	protected function setUp(): void
	{
		parent::setUp();

		$this->trainer = User::factory()->create(['role' => 'trainer']);

		foreach (['Peito', 'Costas', 'Pernas', 'Ombros', 'Bíceps', 'Tríceps', 'Glúteos', 'Panturrilhas', 'Abdômen', 'Corpo Inteiro'] as $name) {
			MuscleGroup::create(['name' => $name]);
		}

		$this->legs = MuscleGroup::where('name', 'Pernas')->firstOrFail();
	}

	private function createStudent(bool $canManage = true): StudentProfile
	{
		$profile = StudentProfile::create([
			'user_id' => User::factory()->create(['role' => 'student'])->id,
			'trainer_id' => $this->trainer->id,
			'cpf' => fake()->unique()->numerify('###.###.###-##'),
		]);

		$profile->can_manage_workouts = $canManage;
		$profile->save();

		return $profile;
	}

	private function fixture(string $name): UploadedFile
	{
		return new UploadedFile(base_path('tests/Fixtures/workout-pdf/' . $name), $name, 'application/pdf', null, true);
	}

	private function payload(array $overrides = []): array
	{
		return array_merge([
			'start_date' => '2026-12-01',
			'workouts' => [[
				'name' => 'Treino A importado',
				'exercises' => [[
					'new_exercise' => ['name' => 'Stiff Halter', 'muscle_group_id' => $this->legs->id],
					'series' => [['type' => 'Válida', 'repetitions' => '7-10', 'rir' => 'FALHA']],
				]],
			]],
		], $overrides);
	}

	public function test_student_previews_pdf(): void
	{
		$profile = $this->createStudent();

		$this->actingAs($profile->user)
			->post('/api/student/managed-workouts/import/preview', ['file' => $this->fixture('planilha-03.pdf')], ['Accept' => 'application/json'])
			->assertOk()
			->assertJsonCount(5, 'workouts')
			->assertJsonPath('workouts.0.name', 'Treino A — Push · Tensional');

		$this->assertSame(0, Workout::count());
	}

	public function test_student_confirms_import_for_own_profile_and_old_workouts_are_deactivated(): void
	{
		$profile = $this->createStudent();
		$old = Workout::create([
			'student_profile_id' => $profile->id,
			'trainer_id' => $this->trainer->id,
			'created_by' => $this->trainer->id,
			'name' => 'Treino antigo',
			'start_date' => '2026-01-01',
			'active' => true,
		]);

		$this->actingAs($profile->user)
			->postJson('/api/student/managed-workouts/import/confirm', $this->payload())
			->assertCreated()
			->assertJsonPath('deactivated_workouts', 1)
			->assertJsonPath('created_exercises', 1);

		$this->assertFalse($old->fresh()->active);

		$imported = Workout::where('name', 'Treino A importado')->sole();
		$this->assertSame($profile->id, $imported->student_profile_id);
		$this->assertSame($this->trainer->id, $imported->trainer_id);
		$this->assertSame($profile->user_id, $imported->created_by);
		$this->assertTrue($imported->active);
		$this->assertSame(1, Exercise::where('name', 'Stiff Halter')->count());
	}

	public function test_student_cannot_import_into_another_profile(): void
	{
		$profile = $this->createStudent();
		$other = $this->createStudent();

		// Um student_profile_id enviado é ignorado: vale sempre o perfil logado.
		$this->actingAs($profile->user)
			->postJson('/api/student/managed-workouts/import/confirm', $this->payload([
				'student_profile_id' => $other->id,
			]))
			->assertCreated();

		$this->assertSame(0, Workout::where('student_profile_id', $other->id)->count());
		$this->assertSame(1, Workout::where('student_profile_id', $profile->id)->count());
	}

	public function test_student_without_permission_cannot_import(): void
	{
		$profile = $this->createStudent(canManage: false);

		$this->actingAs($profile->user)
			->post('/api/student/managed-workouts/import/preview', ['file' => $this->fixture('planilha-02.pdf')], ['Accept' => 'application/json'])
			->assertForbidden();

		$this->actingAs($profile->user)
			->postJson('/api/student/managed-workouts/import/confirm', $this->payload())
			->assertForbidden();

		$this->assertSame(0, Workout::count());
	}
}
