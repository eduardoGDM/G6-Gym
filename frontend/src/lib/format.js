// Converte uma data ISO (ou datetime ISO) para o formato brasileiro dd/mm/aaaa.
//
// - fallback: valor devolvido quando a data está vazia. Padrão "—"; passe `null`
//   para esconder o elemento condicionalmente ({data ? ... : null}).
// - Um valor que não seja ISO volta intacto, sem quebrar em "undefined/undefined".
export const formatDate = (value, fallback = "—") => {
  if (!value) return fallback;

  const [year, month, day] = value.slice(0, 10).split("-");
  if (!year || !month || !day) return value;

  return `${day}/${month}/${year}`;
};

const filled = (value) => value !== null && value !== undefined && value !== "";

/**
 * Sub-cargas de uma série em blocos (Cluster, Muscle Round, Rest Pause) em uma
 * linha: "100×4 · 100×4 · 90×4". Carga no padrão pt-BR, sem casas supérfluas
 * ("82,5"). Bloco sem algum dos valores aparece com "—". null quando nenhum
 * bloco tem valor.
 */
export const formatBlocksSummary = (blocks = []) => {
  const parts = (blocks || []).map((block) => {
    const weight = filled(block?.weight)
      ? Number(block.weight).toLocaleString("pt-BR", {
          maximumFractionDigits: 2,
        })
      : null;
    const reps = filled(block?.repetitions) ? block.repetitions : null;
    if (!weight && !reps) return null;
    return `${weight ?? "—"}×${reps ?? "—"}`;
  });

  return parts.some(Boolean)
    ? parts.map((part) => part ?? "—").join(" · ")
    : null;
};

/**
 * Volume real de uma série executada: com sub-cargas, somado bloco a bloco;
 * sem, carga × reps. null quando não há o que medir. Espelha
 * WorkoutCheckinExerciseSet::performedVolume() no backend.
 */
export const setVolume = (set) => {
  const blocks = (set?.performed_technique_blocks || []).filter(
    (block) => filled(block?.weight) && filled(block?.repetitions),
  );

  if (blocks.length) {
    return blocks.reduce(
      (sum, block) => sum + Number(block.weight) * Number(block.repetitions),
      0,
    );
  }

  if (!filled(set?.performed_weight) || !filled(set?.performed_repetitions)) {
    return null;
  }

  return Number(set.performed_weight) * Number(set.performed_repetitions);
};
