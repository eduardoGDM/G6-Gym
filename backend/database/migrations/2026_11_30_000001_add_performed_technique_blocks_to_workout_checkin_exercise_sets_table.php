<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sub-cargas da série com técnica em blocos (Cluster Set, Muscle Round, Rest
 * Pause...): o que o aluno REALMENTE fez em cada bloco.
 *
 * Um Cluster 4x4x4 é uma série só, mas com três mini-séries que podem ter
 * cargas diferentes (ex.: 100/100/90 kg). `performed_weight` guarda um único
 * número e não dá conta disso. Esta coluna é o par executado da
 * `planned_technique_blocks` (a prescrição congelada no check-in).
 *
 * Formato igual ao da prescrição: lista ordenada de `{weight, repetitions}`.
 *
 * `performed_weight`/`performed_repetitions` continuam preenchidos como RESUMO
 * da série (maior carga e soma das reps), para que histórico, evolução,
 * recordes e dashboard sigam funcionando sem conhecer os blocos.
 */
return new class extends Migration
{
	public function up(): void
	{
		Schema::table('workout_checkin_exercise_sets', function (Blueprint $table) {
			$table->json('performed_technique_blocks')->nullable()->after('planned_technique_blocks');
		});
	}

	public function down(): void
	{
		Schema::table('workout_checkin_exercise_sets', function (Blueprint $table) {
			$table->dropColumn('performed_technique_blocks');
		});
	}
};
