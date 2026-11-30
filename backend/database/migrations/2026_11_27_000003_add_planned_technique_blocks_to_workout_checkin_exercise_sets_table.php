<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Snapshot dos blocos da técnica avançada no check-in, ao lado dos outros
 * campos `planned_*`.
 *
 * Mesma razão dos demais: o check-in congela a prescrição do momento em que o
 * aluno treinou. Sem esta coluna, reabrir um treino de três meses atrás
 * mostraria os blocos que o personal prescreveu HOJE.
 *
 * Sem backfill: nenhuma série tinha blocos antes desta leva de migrations, logo
 * não existe histórico a preencher.
 */
return new class extends Migration
{
	public function up(): void
	{
		Schema::table('workout_checkin_exercise_sets', function (Blueprint $table) {
			$table->json('planned_technique_blocks')->nullable()->after('planned_advanced_technique');
		});
	}

	public function down(): void
	{
		Schema::table('workout_checkin_exercise_sets', function (Blueprint $table) {
			$table->dropColumn('planned_technique_blocks');
		});
	}
};
