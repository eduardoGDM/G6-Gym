<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rest Pause entra no catálogo oficial de técnicas avançadas.
 *
 * Até aqui o personal que prescrevia Rest Pause (ex.: "10 reps + pausa 15s +
 * 10 reps buscando falha") só conseguia descrever a técnica na observação. A
 * importação de planilhas em PDF trouxe o caso para dentro do sistema, então
 * a técnica passa a ser um valor do enum como as demais.
 *
 * O snapshot do check-in (`planned_advanced_technique`) é string livre e não
 * precisa de alteração.
 */
return new class extends Migration
{
	private const TECHNIQUES = ['Drop Set', 'Muscle Round', 'Parciais', 'Backoff Set', 'Cluster Set'];

	public function up(): void
	{
		Schema::table('workout_exercise_series', function (Blueprint $table) {
			$table->enum('advanced_technique', [...self::TECHNIQUES, 'Rest Pause'])
				->nullable()
				->change();
		});
	}

	public function down(): void
	{
		// Séries com Rest Pause não cabem no enum antigo: a técnica é limpa antes
		// de encolher a coluna, preservando o restante da série.
		DB::table('workout_exercise_series')
			->where('advanced_technique', 'Rest Pause')
			->update(['advanced_technique' => null]);

		Schema::table('workout_exercise_series', function (Blueprint $table) {
			$table->enum('advanced_technique', self::TECHNIQUES)
				->nullable()
				->change();
		});
	}
};
