<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Blocos internos da técnica avançada de uma série.
 *
 * Cluster Set e Muscle Round são várias mini-séries dentro da MESMA série, cada
 * uma com carga e repetições próprias (ex.: 100/90/80/70 kg × 5). A coluna
 * `weight` da série guarda um único número e não dá conta disso: até aqui o
 * personal prescrevia a técnica e detalhava as cargas na observação, em texto
 * livre.
 *
 * JSON, e não tabela filha: os blocos nunca são consultados nem agregados
 * sozinhos — sempre viajam com a série que os contém, e são no máximo 8. Uma
 * tabela exigiria model, relação e eager-load em todo caminho que já carrega
 * `series`, sem nada em troca.
 *
 * Formato: lista ordenada de `{weight, repetitions}`, ambos opcionais. A ordem
 * do array É a ordem de execução dos blocos.
 */
return new class extends Migration
{
	public function up(): void
	{
		Schema::table('workout_exercise_series', function (Blueprint $table) {
			$table->json('technique_blocks')->nullable()->after('advanced_technique');
		});
	}

	public function down(): void
	{
		Schema::table('workout_exercise_series', function (Blueprint $table) {
			$table->dropColumn('technique_blocks');
		});
	}
};
