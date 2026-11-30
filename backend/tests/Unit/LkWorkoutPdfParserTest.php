<?php

namespace Tests\Unit;

use App\Support\WorkoutPdf\LkWorkoutPdfParser;
use PHPUnit\Framework\TestCase;

/**
 * Leitura das planilhas no modelo LK. As duas fixtures são planilhas reais
 * (nº 2 e nº 3) com as variações que o parser precisa cobrir.
 */
class LkWorkoutPdfParserTest extends TestCase
{
	private static array $cache = [];

	private function parse(string $fixture): array
	{
		return self::$cache[$fixture] ??= (new LkWorkoutPdfParser())
			->parseFile(__DIR__ . '/../Fixtures/workout-pdf/' . $fixture);
	}

	private function exercise(array $result, string $code): array
	{
		foreach ($result['workouts'] as $workout) {
			foreach ($workout['exercises'] as $exercise) {
				if ($exercise['code'] === $code) {
					return $exercise;
				}
			}
		}

		$this->fail("Exercício {$code} não encontrado.");
	}

	public function test_reads_all_workouts_and_exercises_of_both_sheets(): void
	{
		$sheet2 = $this->parse('planilha-02.pdf');
		$sheet3 = $this->parse('planilha-03.pdf');

		$this->assertSame(['A', 'B', 'C', 'D', 'E'], array_column($sheet2['workouts'], 'letter'));
		$this->assertSame([5, 5, 5, 5, 6], array_map(fn ($w) => count($w['exercises']), $sheet2['workouts']));
		$this->assertSame([6, 6, 6, 6, 6], array_map(fn ($w) => count($w['exercises']), $sheet3['workouts']));
		$this->assertSame([], $sheet2['warnings']);
		$this->assertSame([], $sheet3['warnings']);
	}

	public function test_builds_workout_name_and_description_from_header(): void
	{
		$sheet2 = $this->parse('planilha-02.pdf');
		$sheet3 = $this->parse('planilha-03.pdf');

		$this->assertSame('Treino A — Lower 1', $sheet2['workouts'][0]['name']);
		$this->assertSame('Segunda-feira — Posterior · Quadríceps · Adutora', $sheet2['workouts'][0]['description']);
		$this->assertSame('Treino D — Upper · Cluster', $sheet3['workouts'][3]['name']);
	}

	public function test_series_types_reps_rir_and_cadence(): void
	{
		$stiff = $this->exercise($this->parse('planilha-02.pdf'), 'A2');

		$this->assertSame('Stiff Halter', $stiff['name']);
		$this->assertSame(
			['Aquecimento', 'Reconhecimento', 'Válida', 'Válida', 'Válida'],
			array_column($stiff['series'], 'type')
		);
		$this->assertSame(['8', '2-4', '7-10', '7-10', '7-10'], array_column($stiff['series'], 'repetitions'));
		$this->assertSame([null, null, '2', '0', 'FALHA'], array_column($stiff['series'], 'rir'));
		$this->assertSame('3s exc / 1s conc', $stiff['series'][0]['cadence']);
		$this->assertStringStartsWith('[PRIMÁRIO] CONTRAÇÃO do bíceps femoral', $stiff['notes']);
	}

	public function test_inverted_range_is_normalized(): void
	{
		$series = $this->exercise($this->parse('planilha-02.pdf'), 'B1')['series'];

		$this->assertSame('2-4', $series[2]['repetitions']); // "4–2 reps" no PDF
	}

	public function test_cluster_set_generates_blocks(): void
	{
		$series = $this->exercise($this->parse('planilha-03.pdf'), 'D1')['series'][3];

		$this->assertSame('Cluster Set', $series['advanced_technique']);
		$this->assertSame('4x4x4', $series['repetitions']);
		$this->assertCount(3, $series['technique_blocks']);
		$this->assertSame('Pausa 20s entre os blocos', $series['notes']);
	}

	public function test_muscle_round_short_form_expands_to_six_blocks(): void
	{
		$series = $this->exercise($this->parse('planilha-03.pdf'), 'B4')['series'][3];

		$this->assertSame('Muscle Round', $series['advanced_technique']);
		$this->assertSame('6x6x6x6x6x6', $series['repetitions']);
		$this->assertCount(6, $series['technique_blocks']);
		$this->assertSame('Pausa 15s entre os blocos', $series['notes']);
	}

	public function test_rest_pause_drop_set_and_partials(): void
	{
		$sheet2 = $this->parse('planilha-02.pdf');

		$restPause = $this->exercise($sheet2, 'A4');
		$this->assertSame('Adutora', $restPause['name']); // sufixo "— Rest Pause" removido
		$this->assertSame('Rest Pause', $restPause['series'][3]['advanced_technique']);
		$this->assertSame('10x10', $restPause['series'][3]['repetitions']);
		$this->assertSame('FALHA', $restPause['series'][3]['rir']);

		$drop = $this->exercise($sheet2, 'C5')['series'][3];
		$this->assertSame('Drop Set', $drop['advanced_technique']);
		$this->assertSame('Válida', $drop['type']);

		$partial = $this->exercise($this->parse('planilha-03.pdf'), 'C6')['series'][2];
		$this->assertSame('Parciais', $partial['advanced_technique']);
		$this->assertSame('FALHA', $partial['rir']);
	}

	public function test_max_reps_and_do_not_fail_notes(): void
	{
		$sheet3 = $this->parse('planilha-03.pdf');

		$abs = $this->exercise($sheet3, 'B6')['series'][0];
		$this->assertNull($abs['repetitions']);
		$this->assertSame('controlado', $abs['cadence']);
		$this->assertSame('Máximo de repetições controladas', $abs['notes']);

		$warmup = $this->exercise($sheet3, 'C1')['series'];
		$this->assertSame(['Aquecimento', 'Aquecimento', 'Aquecimento'], array_column($warmup, 'type'));
		$this->assertSame('Não chegar à falha', $warmup[0]['notes']);
	}

	public function test_rir_range_keeps_first_value_and_notes_the_range(): void
	{
		$series = $this->exercise($this->parse('planilha-02.pdf'), 'E6')['series'][3];

		$this->assertSame('1', $series['rir']);
		$this->assertSame('RIR 1–0', $series['notes']);
	}

	public function test_text_without_workouts_returns_empty(): void
	{
		$result = (new LkWorkoutPdfParser())->parseText("Um PDF qualquer\nsem treinos");

		$this->assertSame([], $result['workouts']);
	}
}
