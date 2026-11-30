<?php

namespace App\Support\WorkoutPdf;

use App\Models\Exercise;
use App\Models\MuscleGroup;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Vincula o nome de um exercício vindo da planilha ao catálogo do sistema.
 *
 * Regra: só vincula com certeza. A comparação é EXATA depois de normalizar
 * (caixa, acento, pontuação) ou via uma lista curta de apelidos. Não existe
 * busca "por parecido" de propósito: "Cadeira Flexora" (sentado) e "Mesa
 * Flexora" (deitado) são exercícios diferentes, e "Stiff Halter" ligado a
 * "Stiff" (barra) misturaria o histórico de carga do aluno. Na dúvida, o
 * exercício é marcado como novo — duplicado se corrige depois, histórico
 * misturado não.
 *
 * Exercício novo recebe um grupo muscular sugerido por palavras-chave do nome.
 */
class ExerciseMatcher
{
	/**
	 * Apelidos: nome normalizado na planilha → nome normalizado no catálogo.
	 * Só entram equivalências sem ambiguidade nenhuma.
	 */
	private const ALIASES = [
		'extensora' => 'cadeira extensora',
		'cross over' => 'crossover',
		'flexora deitado' => 'mesa flexora',
	];

	/**
	 * Palavra-chave (normalizada) → nome do grupo muscular. A ORDEM importa: as
	 * regras mais específicas vêm antes ("crucifixo inverso" é ombro, só
	 * "crucifixo" é peito; "elevacao pelvica" é glúteo, "elevacao lateral" é
	 * ombro).
	 */
	private const MUSCLE_GROUP_KEYWORDS = [
		['panturrilha', 'Panturrilhas'],
		['abdominal', 'Abdômen'],
		['prancha', 'Abdômen'],
		['elevacao pelvica', 'Glúteos'],
		['abdutora', 'Glúteos'],
		['abducao', 'Glúteos'],
		['gluteo', 'Glúteos'],
		['coice', 'Glúteos'],
		['flexora', 'Pernas'],
		['extensora', 'Pernas'],
		['adutora', 'Pernas'],
		['stiff', 'Pernas'],
		['terra', 'Pernas'],
		['agachamento', 'Pernas'],
		['leg press', 'Pernas'],
		['hack', 'Pernas'],
		['bulgaro', 'Pernas'],
		['afundo', 'Pernas'],
		['passada', 'Pernas'],
		['triceps', 'Tríceps'],
		['rosca', 'Bíceps'],
		['biceps', 'Bíceps'],
		['crucifixo inverso', 'Ombros'],
		['elevacao lateral', 'Ombros'],
		['elevacao frontal', 'Ombros'],
		['elevacao unilateral', 'Ombros'],
		['desenvolvimento', 'Ombros'],
		['remada', 'Costas'],
		['puxada', 'Costas'],
		['pulldown', 'Costas'],
		['barra fixa', 'Costas'],
		['pullover', 'Costas'],
		['supino', 'Peito'],
		['crucifixo', 'Peito'],
		['cross', 'Peito'],
		['peck', 'Peito'],
	];

	private const FALLBACK_MUSCLE_GROUP = 'Corpo Inteiro';

	/** @var array<string, Exercise> nome normalizado → exercício */
	private array $catalog = [];

	/** @var Collection<int, MuscleGroup> */
	private Collection $muscleGroups;

	public function __construct()
	{
		$this->muscleGroups = MuscleGroup::orderBy('id')->get();

		Exercise::with('muscleGroup')->orderBy('id')->get()->each(function (Exercise $exercise) {
			// Em nomes repetidos no catálogo, vale o mais antigo.
			$this->catalog[self::normalize($exercise->name)] ??= $exercise;
		});
	}

	public static function normalize(string $name): string
	{
		$ascii = Str::lower(Str::ascii($name));

		return trim(preg_replace('/[^a-z0-9]+/', ' ', $ascii));
	}

	/**
	 * @return array{status: 'matched'|'new', exercise: ?array, suggested_muscle_group_id: ?int}
	 */
	public function match(string $name): array
	{
		$exercise = $this->find($name);

		if ($exercise !== null) {
			return [
				'status' => 'matched',
				'exercise' => [
					'id' => $exercise->id,
					'name' => $exercise->name,
					'muscle_group' => $exercise->muscleGroup?->only(['id', 'name']),
				],
				'suggested_muscle_group_id' => $exercise->muscle_group_id,
			];
		}

		return [
			'status' => 'new',
			'exercise' => null,
			'suggested_muscle_group_id' => $this->guessMuscleGroupId($name),
		];
	}

	public function find(string $name): ?Exercise
	{
		$key = self::normalize($name);

		if (isset($this->catalog[$key])) {
			return $this->catalog[$key];
		}

		$alias = self::ALIASES[$key] ?? null;

		return $alias !== null ? ($this->catalog[$alias] ?? null) : null;
	}

	/** Registra no cache um exercício recém-criado, para não duplicá-lo. */
	public function remember(Exercise $exercise): void
	{
		$this->catalog[self::normalize($exercise->name)] = $exercise;
	}

	public function guessMuscleGroupId(string $name): ?int
	{
		$key = ' ' . self::normalize($name) . ' ';

		foreach (self::MUSCLE_GROUP_KEYWORDS as [$keyword, $groupName]) {
			if (str_contains($key, ' ' . $keyword)) {
				$id = $this->muscleGroupIdByName($groupName);
				if ($id !== null) {
					return $id;
				}
			}
		}

		return $this->muscleGroupIdByName(self::FALLBACK_MUSCLE_GROUP)
			?? $this->muscleGroups->first()?->id;
	}

	private function muscleGroupIdByName(string $name): ?int
	{
		$target = self::normalize($name);

		return $this->muscleGroups
			->first(fn (MuscleGroup $group) => self::normalize($group->name) === $target)
			?->id;
	}
}
