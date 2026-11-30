export const hasValue = (value) =>
  value !== null && value !== undefined && value !== "";

const emptyToNull = (value) => (hasValue(value) ? value : null);

/**
 * Uma série só pode ser marcada como feita tendo carga E repetições. É a trava
 * principal do registro: como `completed` é inferido de "tem valores salvos"
 * (ver buildExerciseDefaults), exigir os dois aqui faz a inferência nunca
 * discordar da realidade — série feita e vazia deixa de ser possível.
 *
 * Usa `hasValue`, nunca truthiness: carga `0` é peso corporal (paralelas,
 * flexão), valor legítimo, e `!0` travaria o aluno justamente nesses exercícios.
 */
export const canCompleteSet = (set) =>
  hasBlocks(set)
    ? set.blocks.every(
        (block) => hasValue(block?.weight) && hasValue(block?.repetitions),
      )
    : hasValue(set?.performed_weight) && hasValue(set?.performed_repetitions);

// ── Sub-cargas: séries em blocos (Cluster, Muscle Round, Rest Pause...) ────

/** A série é registrada bloco a bloco (sub-cargas)? */
export const hasBlocks = (set) =>
  Array.isArray(set?.blocks) && set.blocks.length > 0;

const BLOCK_REPETITIONS_REGEX = /^\d+(x\d+)+$/;

/**
 * Blocos prescritos da série. Vêm de `technique_blocks`; em treinos antigos,
 * montados antes dos blocos existirem, são deduzidos das reps "4x4x4" quando a
 * série tem técnica avançada. null = série comum, registrada com um valor só.
 */
export const resolvePlannedBlocks = (series) => {
  if (
    Array.isArray(series?.technique_blocks) &&
    series.technique_blocks.length
  ) {
    return series.technique_blocks.map((block) => ({
      weight: block?.weight ?? null,
      repetitions: block?.repetitions ?? null,
    }));
  }

  const repetitions = String(series?.repetitions ?? "");
  if (series?.advanced_technique && BLOCK_REPETITIONS_REGEX.test(repetitions)) {
    return repetitions
      .split("x")
      .map((reps) => ({ weight: null, repetitions: Number(reps) }));
  }

  return null;
};

/**
 * Resumo da série a partir das sub-cargas, igual ao que o backend grava:
 * maior carga e soma das reps (100×4 · 100×4 · 90×4 → 100 kg × 12).
 */
export const summarizeBlocks = (blocks = []) => {
  const weights = blocks
    .map((b) => b?.weight)
    .filter(hasValue)
    .map(Number);
  const reps = blocks
    .map((b) => b?.repetitions)
    .filter(hasValue)
    .map(Number);

  return {
    weight: weights.length ? Math.max(...weights) : null,
    repetitions: reps.length
      ? reps.reduce((sum, value) => sum + value, 0)
      : null,
  };
};

// Leitura "100×4 · 100×4 · 90×4" das sub-cargas — compartilhada com os
// históricos, por isso mora em lib/format.
export { formatBlocksSummary } from "../../../lib/format";

// Carga vem como decimal em string ("30.00"); exibimos sem casas supérfluas e
// no padrão pt-BR ("82,5").
export const formatWeight = (value) => {
  if (!hasValue(value)) return null;
  const number = Number(value);
  return Number.isNaN(number)
    ? String(value)
    : number.toLocaleString("pt-BR", { maximumFractionDigits: 2 });
};

/**
 * Resumo "40 kg × 12" de uma série. Retorna null quando nada foi informado.
 */
export const formatSetSummary = (weight, repetitions) => {
  const formattedWeight = formatWeight(weight);
  const parts = [
    formattedWeight ? `${formattedWeight} kg` : null,
    hasValue(repetitions) ? String(repetitions) : null,
  ].filter(Boolean);

  return parts.length ? parts.join(" × ") : null;
};

/**
 * Compara dois valores numéricos vindos de input/API ("40" e "40.00" são iguais).
 */
export const sameNumber = (a, b) => {
  if (!hasValue(a) && !hasValue(b)) return true;
  if (!hasValue(a) || !hasValue(b)) return false;
  return Number(a) === Number(b);
};

const isSetDone = (set) => Boolean(set?.completed);

export const isExerciseDone = (exercise) =>
  (exercise?.sets || []).every(isSetDone);

export const countSets = (exercises = []) =>
  exercises.reduce(
    (acc, exercise) => {
      const sets = exercise?.sets || [];
      acc.total += sets.length;
      acc.done += sets.filter(isSetDone).length;
      return acc;
    },
    { done: 0, total: 0 },
  );

/**
 * Índice do primeiro exercício com série pendente, procurando a partir de
 * `from` (exclusivo) e dando a volta na lista. null quando tudo foi feito.
 */
export const findNextOpenExercise = (exercises = [], from = -1) => {
  const total = exercises.length;

  for (let step = 1; step <= total; step += 1) {
    const index = (from + step + total) % total;
    if (!isExerciseDone(exercises[index])) return index;
  }

  return null;
};

/**
 * Payload do check-in. `completed` só é enviado ao finalizar o treino — o
 * autosave omite o campo para que a API mantenha o check-in em andamento (e não
 * reabra um treino já finalizado que o aluno esteja editando).
 */
export const buildCheckinPayload = (workoutId, data, { completed } = {}) => ({
  workout_id: Number(workoutId),
  performed_at: data.performed_at,
  ...(completed === undefined ? {} : { completed }),
  notes: emptyToNull(data.notes),
  exercises: (data.exercises || []).map((item) => ({
    exercise_id: item.exercise_id,
    notes: emptyToNull(item.notes),
    sets: (item.sets || []).map((set) => {
      // Série não marcada como feita: os valores na tela são só a sugestão da
      // prescrição e não podem ser registrados como executados.
      const done = isSetDone(set);

      // Série em blocos: as sub-cargas são o registro; carga e reps da série
      // vão como resumo (o backend recalcula o mesmo resumo a partir delas).
      if (hasBlocks(set)) {
        const summary = summarizeBlocks(set.blocks);

        return {
          set_number: set.set_number,
          performed_weight: done ? summary.weight : null,
          performed_repetitions: done ? summary.repetitions : null,
          performed_technique_blocks: done
            ? set.blocks.map((block) => ({
                weight: emptyToNull(block?.weight),
                repetitions: emptyToNull(block?.repetitions),
              }))
            : null,
          performed_rest_time: done
            ? emptyToNull(set.performed_rest_time)
            : null,
          notes: emptyToNull(set.notes),
        };
      }

      return {
        set_number: set.set_number,
        performed_weight: done ? emptyToNull(set.performed_weight) : null,
        performed_repetitions: done
          ? emptyToNull(set.performed_repetitions)
          : null,
        performed_rest_time: done ? emptyToNull(set.performed_rest_time) : null,
        notes: emptyToNull(set.notes),
      };
    }),
  })),
});

export const buildExerciseDefaults = (
  workoutExercises = [],
  checkin = null,
) => {
  const checkinByExerciseId = new Map(
    (checkin?.exercises || []).map((item) => [item.exercise_id, item]),
  );

  return [...workoutExercises]
    .sort((a, b) => a.order - b.order)
    .map((item) => {
      const existingExercise = checkinByExerciseId.get(item.exercise_id);
      const existingSetByNumber = new Map(
        (existingExercise?.sets || []).map((set) => [set.set_number, set]),
      );

      const series = [...(item.series || [])].sort((a, b) => a.order - b.order);

      return {
        exercise_id: item.exercise_id,
        exercise_name: item.exercise?.name || `Exercício #${item.exercise_id}`,
        muscle_group: item.exercise?.muscle_group?.name || "",
        video_url: item.exercise?.video_url || null,
        notes: existingExercise?.notes || "",
        sets: series.map((s) => {
          const existingSet = existingSetByNumber.get(s.order);

          // Repetições prescritas podem ser uma faixa (ex.: "7-12"), que não é
          // um valor válido para o input numérico de repetições realizadas.
          // Só pré-preenchemos quando a prescrição é um número único.
          const isSingleNumberReps = /^\d+$/.test(String(s.repetitions ?? ""));

          // Sub-cargas: um par carga/reps por bloco. Retomando um check-in,
          // vale o que foi registrado; senão, a prescrição de cada bloco (carga
          // do bloco ou da série, reps do bloco) como ponto de partida.
          const plannedBlocks = resolvePlannedBlocks(s);
          const savedBlocks = existingSet?.performed_technique_blocks;
          const blocks = plannedBlocks
            ? plannedBlocks.map((planned, blockIndex) => {
                const saved = savedBlocks?.[blockIndex];
                return {
                  weight: saved?.weight ?? planned.weight ?? s.weight ?? "",
                  repetitions: saved?.repetitions ?? planned.repetitions ?? "",
                };
              })
            : null;

          return {
            set_number: s.order,
            // Só séries marcadas como feitas são gravadas com valores (ver
            // buildCheckinPayload), então valor salvo = série concluída.
            completed:
              hasValue(existingSet?.performed_weight) ||
              hasValue(existingSet?.performed_repetitions),
            planned_blocks: plannedBlocks,
            blocks,
            planned_type: s.type || "",
            planned_repetitions: s.repetitions ?? "",
            planned_rir: s.rir ?? "",
            planned_cadence: s.cadence || "",
            planned_advanced_technique: s.advanced_technique || "",
            planned_weight: s.weight,
            planned_rest_time: s.rest_time,
            performed_weight: existingSet?.performed_weight ?? s.weight ?? "",
            performed_repetitions:
              existingSet?.performed_repetitions ??
              (isSingleNumberReps ? s.repetitions : ""),
            performed_rest_time:
              existingSet?.performed_rest_time ?? s.rest_time ?? "",
            notes: existingSet?.notes || "",
          };
        }),
      };
    });
};

/**
 * Rascunhos locais gravados antes da marcação de série feita não têm
 * `completed`. Naquela versão tudo o que estava na tela era enviado como
 * executado, então tratamos essas séries como concluídas para não apagar dados
 * ao sincronizar o rascunho.
 */
export const normalizeDraft = (draft) =>
  draft
    ? {
        ...draft,
        exercises: (draft.exercises || []).map((exercise) => ({
          ...exercise,
          sets: (exercise.sets || []).map((set) => ({
            ...set,
            completed: set.completed ?? true,
          })),
        })),
      }
    : null;

const PRESCRIPTION_KEYS = [
  "planned_type",
  "planned_repetitions",
  "planned_weight",
  "planned_rir",
  "planned_cadence",
  "planned_advanced_technique",
];

/**
 * Separa a prescrição das séries em `common` (igual em todas — exibida uma vez
 * no exercício) e `perSet` (o que muda de série para série).
 */
export const splitPrescription = (sets = []) => {
  if (sets.length === 0) return { common: [], perSet: [] };

  const [first] = sets;
  const common = PRESCRIPTION_KEYS.filter((key) =>
    sets.every((set) =>
      key === "planned_weight"
        ? sameNumber(set[key], first[key])
        : String(set[key] ?? "") === String(first[key] ?? ""),
    ),
  );

  return {
    common,
    perSet: PRESCRIPTION_KEYS.filter((key) => !common.includes(key)),
  };
};
