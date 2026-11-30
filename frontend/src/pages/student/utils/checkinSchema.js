import * as yup from "yup";

export const getTodayISO = () => {
  const now = new Date();
  const year = now.getFullYear();
  const month = String(now.getMonth() + 1).padStart(2, "0");
  const day = String(now.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
};

const emptyToUndefined = (value, originalValue) =>
  originalValue === "" ? undefined : value;

const optionalNumber = (min) =>
  yup
    .number()
    .transform(emptyToUndefined)
    .typeError("Informe um número válido")
    .nullable()
    .notRequired()
    .min(min, `O valor deve ser maior ou igual a ${min}`);

export const checkinSetSchema = yup.object({
  set_number: yup.number().required(),
  // Série marcada como feita precisa dos dois valores. A trava principal é no
  // botão de marcar (ver canCompleteSet); isto é a rede para rascunho local de
  // versão antiga, que o normalizeDraft marca como concluído sem exigir valores.
  completed: yup.boolean().nullable().notRequired(),
  // Série em blocos (sub-cargas) é registrada bloco a bloco: carga e reps da
  // série só são exigidas quando ela NÃO tem blocos.
  performed_weight: optionalNumber(0).when(["completed", "blocks"], {
    is: (completed, blocks) => completed && !blocks?.length,
    then: (schema) => schema.required("Informe a carga da série feita"),
  }),
  performed_repetitions: optionalNumber(0).when(["completed", "blocks"], {
    is: (completed, blocks) => completed && !blocks?.length,
    then: (schema) => schema.required("Informe as repetições da série feita"),
  }),
  blocks: yup
    .array()
    .of(
      yup.object({
        weight: optionalNumber(0),
        repetitions: optionalNumber(0),
      }),
    )
    .nullable()
    .notRequired()
    .test(
      "blocks-complete",
      "Informe carga e repetições de todos os blocos",
      function (blocks) {
        if (!this.parent?.completed || !blocks?.length) return true;
        return blocks.every(
          (block) =>
            block?.weight !== undefined &&
            block?.weight !== null &&
            block?.repetitions !== undefined &&
            block?.repetitions !== null,
        );
      },
    ),
  performed_rest_time: optionalNumber(0),
  notes: yup.string().trim().nullable().notRequired(),
});

export const checkinExerciseSchema = yup.object({
  exercise_id: yup.number().required(),
  notes: yup.string().trim().nullable().notRequired(),
  sets: yup.array().of(checkinSetSchema),
});

export const checkinSchema = yup.object({
  performed_at: yup
    .string()
    .trim()
    .required("Informe a data do treino")
    .max(10, "Data inválida")
    .test(
      "not-future",
      "A data não pode ser no futuro",
      (value) => !value || value <= getTodayISO(),
    ),
  notes: yup.string().trim().nullable().notRequired(),
  exercises: yup
    .array()
    .of(checkinExerciseSchema)
    .min(1, "Este treino não possui exercícios cadastrados"),
});
