<?php

namespace App\Support\WorkoutPdf;

use Smalot\PdfParser\Parser;

/**
 * Lê as planilhas de treino no modelo "LK Treinamento Personalizado" e as
 * converte para a estrutura de treino do sistema: treinos (A, B, C...) →
 * exercícios → séries, no mesmo formato aceito por ManagesWorkouts.
 *
 * O parser é puro: não consulta o banco. Vincular cada exercício ao catálogo é
 * responsabilidade do ExerciseMatcher.
 *
 * Layout esperado (texto extraído do PDF, uma linha por item):
 *
 *   TREINO A — LOWER 1 — SEGUNDA-FEIRA  |  POSTERIOR · QUADRÍCEPS
 *   A1<TAB>Mesa Flexora
 *   Cadência: 3s exc / 1s conc
 *   2x válidas 2x Cluster 4x4x4<TAB>l<TAB>10 reps — aquecimento   ← método + 1ª série
 *   l<TAB>6 reps — reconhecimento                                  ← "l" é o marcador
 *   l<TAB>Cluster 4x4x4 (0RIR)
 *   [ PRIMÁRIO ]                                                   ← início das observações
 *   CONTRAÇÃO do bíceps femoral...
 *   Cadência: 3s exc / 1s conc
 *   DESCANSO: ...                                                  ← fim da página
 *
 * O resumo da coluna "Séries / Método" é ignorado: o detalhamento série a série
 * traz a mesma informação com mais precisão.
 */
class LkWorkoutPdfParser
{
	private const WEEKDAYS = [
		'SEGUNDA', 'TERCA', 'TERÇA', 'QUARTA', 'QUINTA', 'SEXTA', 'SABADO', 'SÁBADO', 'DOMINGO',
	];

	/** Sufixos que nomeiam a técnica e não fazem parte do nome do exercício. */
	public const TECHNIQUE_SUFFIXES = [
		'Cluster', 'Cluster Set', 'Rest Pause', 'Muscle Round', 'Drop Set', 'Drop', 'Parciais', 'Backoff Set',
	];

	/** Lê o arquivo PDF e devolve a estrutura de treinos. */
	public function parseFile(string $path): array
	{
		$pdf = (new Parser())->parseFile($path);

		$pages = array_map(fn ($page) => $page->getText(), $pdf->getPages());

		return $this->parseText(implode("\n", $pages));
	}

	/**
	 * @return array{workouts: array<int, array>, warnings: array<int, string>}
	 */
	public function parseText(string $text): array
	{
		$workouts = [];
		$warnings = [];

		$workout = null;   // treino em montagem
		$exercise = null;  // exercício em montagem
		$phase = null;     // header | method | series | notes

		$flushExercise = function () use (&$workout, &$exercise, &$phase) {
			if ($workout !== null && $exercise !== null) {
				$workout['exercises'][] = $this->finishExercise($exercise);
			}
			$exercise = null;
			$phase = null;
		};

		$flushWorkout = function () use (&$workouts, &$workout, $flushExercise) {
			$flushExercise();
			if ($workout !== null) {
				$workouts[] = $workout;
			}
			$workout = null;
		};

		foreach (preg_split('/\R/u', $this->normalizeText($text)) as $rawLine) {
			$line = trim($rawLine);

			if ($line === '' || $this->isPageChrome($line)) {
				continue;
			}

			// Rodapé de descanso / glossário fecham a tabela da página.
			if (str_starts_with($line, 'DESCANSO:') || str_starts_with($line, 'GLOSSÁRIO')) {
				$flushExercise();
				continue;
			}

			if (preg_match('/^TREINO\s+([A-Z])\s+—\s+(.+)$/u', $line, $m)) {
				$flushWorkout();
				$workout = $this->buildWorkout($m[1], $m[2]);
				continue;
			}

			if ($workout === null) {
				continue; // capa, resumo da semana, glossário...
			}

			if (preg_match('/^([A-Z])(\d{1,2})\t+(.+)$/u', $line, $m) && $m[1] === $workout['letter']) {
				$flushExercise();
				$exercise = [
					'code' => $m[1] . $m[2],
					'source_name' => trim($m[3]),
					'cadence' => null,
					'tag' => null,
					'notes' => [],
					'bullets' => [],
				];
				$phase = 'header';
				continue;
			}

			if ($exercise === null) {
				continue;
			}

			if (preg_match('/^\[\s*(.+?)\s*\]$/u', $line, $m)) {
				$exercise['tag'] = mb_strtoupper($m[1]);
				$phase = 'notes';
				continue;
			}

			if (preg_match('/^Cadência:\s*(.+)$/u', $line, $m)) {
				$exercise['cadence'] ??= trim($m[1]);
				if ($phase === 'header') {
					$phase = 'method';
				}
				continue;
			}

			if ($phase === 'notes') {
				// A cadência às vezes "cola" no fim da última linha da observação.
				$note = trim(preg_replace('/\s*Cadência:.*$/u', '', $line));
				if ($note !== '') {
					$exercise['notes'][] = $note;
				}
				continue;
			}

			// Linhas da coluna "Séries / Método" e dos marcadores de série. A 1ª
			// série costuma vir na mesma linha do método, separada por "<TAB>l<TAB>".
			$parts = preg_split('/(?:^|\t)l\t/u', $rawLine);
			$methodPart = array_shift($parts);

			if (trim($methodPart) !== '' && $phase !== 'series') {
				$phase = 'method';
			}

			foreach ($parts as $bullet) {
				$exercise['bullets'][] = trim($bullet);
				$phase = 'series';
			}

			if ($phase === 'series' && $parts === [] && trim($methodPart) !== '' && $exercise['bullets'] !== []) {
				// Quebra de linha dentro de uma série: junta à anterior.
				$last = array_key_last($exercise['bullets']);
				$exercise['bullets'][$last] .= ' ' . trim($methodPart);
			}
		}

		$flushWorkout();

		foreach ($workouts as $workout) {
			if ($workout['exercises'] === []) {
				$warnings[] = "O treino {$workout['letter']} não tem exercícios reconhecidos.";
			}
			foreach ($workout['exercises'] as $item) {
				if ($item['series'] === []) {
					$warnings[] = "O exercício {$item['code']} ({$item['source_name']}) não tem séries reconhecidas.";
				}
			}
		}

		return [
			'workouts' => $workouts,
			'warnings' => $warnings,
		];
	}

	/**
	 * Converte uma linha do detalhamento ("7–10 reps — válida (2RIR)") em série.
	 */
	public function parseSeriesLine(string $text, int $order, ?string $cadence = null): array
	{
		$text = trim(preg_replace('/\s+/u', ' ', $text));
		$lower = mb_strtolower($text);

		$type = match (true) {
			str_contains($lower, 'aquecimento') => 'Aquecimento',
			str_contains($lower, 'reconhecimento') => 'Reconhecimento',
			default => 'Válida',
		};

		$rir = null;
		$notes = [];

		if (preg_match('/\(\s*FALHA\s*\)/u', $text)) {
			$rir = 'FALHA';
		} elseif (preg_match('/\((\d)\s*(?:-\s*(\d))?\s*RIR\)/u', $text, $m)) {
			$rir = $m[1];
			if (isset($m[2]) && $m[2] !== '') {
				$notes[] = "RIR {$m[1]}–{$m[2]}";
			}
		}

		$technique = null;
		$repetitions = null;
		$blocks = null;

		if (preg_match('/Cluster\s+(\d+(?:x\d+)+)/iu', $text, $m)) {
			$technique = 'Cluster Set';
			$repetitions = $m[1];
		} elseif (str_contains($lower, 'muscle round')) {
			$technique = 'Muscle Round';
			$repetitions = '6x6x6x6x6x6';
			if (preg_match('/(\d+(?:x\d+)+)/u', $text, $m)) {
				$tokens = explode('x', $m[1]);
				// "6x6" na planilha é "6 mini-séries de 6", não "6 e 6 reps".
				$repetitions = count($tokens) === 2
					? implode('x', array_fill(0, (int) $tokens[0], $tokens[1]))
					: $m[1];
			}
		} elseif (preg_match('/(\d+)\s*reps?\s*\+\s*pausa\s*(\d+)\s*s\s*\+\s*(\d+)\s*reps?/iu', $text, $m)) {
			$technique = 'Rest Pause';
			$repetitions = "{$m[1]}x{$m[3]}";
			$notes[] = "Pausa {$m[2]}s entre os blocos";
		} elseif (preg_match('/^(\d+)\s*(?:-\s*(\d+))?\s*reps?\b/iu', $text, $m)) {
			$repetitions = $this->normalizeRange((int) $m[1], isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null);
		} elseif (str_contains($lower, 'máx') || str_contains($lower, 'max')) {
			$notes[] = 'Máximo de repetições controladas';
		}

		if ($technique !== null && in_array($technique, ['Cluster Set', 'Muscle Round'], true)
			&& preg_match('/pausa\s*(\d+)\s*s\b|(\d+)\s*s\s*pausa/iu', $text, $m)) {
			// "pausa 20s" (Cluster) ou "15s pausa" (Muscle Round).
			$seconds = ($m[1] ?? '') !== '' ? $m[1] : $m[2];
			$notes[] = "Pausa {$seconds}s entre os blocos";
		}

		if (preg_match('/DROP\s*(\d+)\s*%/iu', $text, $m)) {
			$technique ??= 'Drop Set';
			$notes[] = "Drop de {$m[1]}% da carga";
		} elseif ($technique === null && preg_match('/\bDROP\b/iu', $text)) {
			$technique = 'Drop Set';
		}

		if ($technique === null && preg_match('/\+\s*Parcia/iu', $text)) {
			$technique = 'Parciais';
		}

		if (str_contains($lower, 'não falhar') || str_contains($lower, 'nao falhar')) {
			$notes[] = 'Não chegar à falha';
		}

		if ($repetitions !== null && str_contains($repetitions, 'x')) {
			$blocks = array_map(
				fn ($reps) => ['weight' => null, 'repetitions' => (int) $reps],
				explode('x', $repetitions)
			);
		}

		return [
			'order' => $order,
			'type' => $type,
			'repetitions' => $repetitions,
			'weight' => null,
			'rest_time' => null,
			'rir' => $rir,
			'advanced_technique' => $technique,
			'technique_blocks' => $blocks,
			'cadence' => $cadence !== null ? mb_substr($cadence, 0, 50) : null,
			'duration' => null,
			'notes' => $notes !== [] ? implode(' · ', $notes) : null,
			'source_text' => $text,
		];
	}

	/** Remove do nome o sufixo de técnica: "Adutora — Rest Pause" → "Adutora". */
	public static function cleanExerciseName(string $name): string
	{
		$suffixes = implode('|', array_map(fn ($s) => preg_quote($s, '/'), self::TECHNIQUE_SUFFIXES));

		return trim(preg_replace('/\s+[—–-]\s+(?:' . $suffixes . ')\s*$/iu', '', trim($name)));
	}

	private function finishExercise(array $exercise): array
	{
		$series = [];
		foreach ($exercise['bullets'] as $index => $bullet) {
			if ($bullet === '') {
				continue;
			}
			$series[] = $this->parseSeriesLine($bullet, count($series) + 1, $exercise['cadence']);
		}

		$notes = trim(implode(' ', $exercise['notes']));
		if ($exercise['tag'] !== null) {
			$notes = trim("[{$exercise['tag']}] {$notes}");
		}

		return [
			'code' => $exercise['code'],
			'source_name' => $exercise['source_name'],
			'name' => self::cleanExerciseName($exercise['source_name']),
			'notes' => $notes !== '' ? $notes : null,
			'series' => $series,
		];
	}

	private function buildWorkout(string $letter, string $rest): array
	{
		[$titlePart, $focus] = array_pad(array_map('trim', preg_split('/\s+\|\s+/u', $rest, 2)), 2, null);

		$nameParts = [];
		$day = null;

		foreach (array_map('trim', explode('—', $titlePart)) as $part) {
			if ($part === '') {
				continue;
			}
			if ($this->isWeekday($part)) {
				$day = $this->sentenceCase($part);
			} else {
				$nameParts[] = $this->titleCase($part);
			}
		}

		$name = "Treino {$letter}" . ($nameParts !== [] ? ' — ' . implode(' · ', $nameParts) : '');

		$descriptionParts = array_filter([
			$day,
			$focus !== null ? implode(' · ', array_map(fn ($p) => $this->sentenceCase(trim($p)), explode('·', $focus))) : null,
		]);

		return [
			'letter' => $letter,
			'name' => $name,
			'description' => $descriptionParts !== [] ? implode(' — ', $descriptionParts) : null,
			'exercises' => [],
		];
	}

	private function normalizeText(string $text): string
	{
		$text = str_replace(["\u{2013}", "\u{2012}"], '-', $text);  // en dash → hífen
		$text = str_replace("\u{00AE}", '→', $text);                 // seta perdida na extração
		$text = str_replace("\u{00A0}", ' ', $text);

		// "(<TAB>FALHA<TAB>)": o destaque em vermelho vira um trecho separado.
		return preg_replace('/\(\s*FALHA\s*\)/u', '(FALHA)', $text);
	}

	private function isPageChrome(string $line): bool
	{
		return (bool) preg_match('/^(\d{3}\s*·|PROGRAMA DE TREINAMENTO|Pág\.\s*\d|Material de uso|CÓD\s)/u', $line);
	}

	private function isWeekday(string $part): bool
	{
		$upper = mb_strtoupper($part);
		foreach (self::WEEKDAYS as $day) {
			if (str_starts_with($upper, $day)) {
				return true;
			}
		}

		return false;
	}

	private function normalizeRange(int $a, ?int $b): string
	{
		if ($b === null || $a === $b) {
			return (string) $a;
		}

		return min($a, $b) . '-' . max($a, $b);
	}

	private function titleCase(string $value): string
	{
		return mb_convert_case(mb_strtolower($value), MB_CASE_TITLE);
	}

	private function sentenceCase(string $value): string
	{
		$lower = mb_strtolower($value);

		return mb_strtoupper(mb_substr($lower, 0, 1)) . mb_substr($lower, 1);
	}
}
