import * as yup from "yup";

// Validação da importação de planilha em PDF.
//
// Etapa 1 (upload): aluno + arquivo.
// Etapa 2 (revisão): datas, nome de cada treino e, para cada exercício, OU um
// exercício do catálogo OU os dados de um exercício novo (nome + grupo).
// As séries vêm prontas do PDF e não passam pelo formulário.

const MAX_PDF_SIZE = 10 * 1024 * 1024;

export const importUploadSchema = yup.object({
  // O aluno importa para si mesmo (contexto `isStudent`): sem seleção de aluno.
  student_profile_id: yup.string().when("$isStudent", {
    is: true,
    then: (schema) => schema.notRequired(),
    otherwise: (schema) => schema.required("Selecione o aluno."),
  }),
  file: yup
    .mixed()
    .test("required", "Selecione o arquivo PDF da planilha.", (value) =>
      Boolean(value?.[0]),
    )
    .test(
      "type",
      "O arquivo precisa ser um PDF.",
      (value) =>
        !value?.[0] ||
        value[0].type === "application/pdf" ||
        value[0].name?.toLowerCase().endsWith(".pdf"),
    )
    .test(
      "size",
      "O PDF pode ter no máximo 10 MB.",
      (value) => !value?.[0] || value[0].size <= MAX_PDF_SIZE,
    ),
});

const importExerciseSchema = yup.object({
  mode: yup.string().oneOf(["existing", "new"]).required(),
  exercise_id: yup.string().when("mode", {
    is: "existing",
    then: (schema) => schema.required("Selecione um exercício do catálogo."),
    otherwise: (schema) => schema.nullable().notRequired(),
  }),
  new_name: yup.string().when("mode", {
    is: "new",
    then: (schema) =>
      schema
        .trim()
        .required("Informe o nome do novo exercício.")
        .max(255, "Máximo de 255 caracteres."),
    otherwise: (schema) => schema.nullable().notRequired(),
  }),
  new_muscle_group_id: yup.string().when("mode", {
    is: "new",
    then: (schema) => schema.required("Selecione o grupo muscular."),
    otherwise: (schema) => schema.nullable().notRequired(),
  }),
});

export const importReviewSchema = yup.object({
  start_date: yup.string().required("Informe a data de início."),
  end_date: yup
    .string()
    .nullable()
    .notRequired()
    .test(
      "after-start",
      "A data de término deve ser igual ou posterior à de início.",
      function (value) {
        const { start_date: start } = this.parent;
        return !value || !start || value >= start;
      },
    ),
  workouts: yup
    .array()
    .of(
      yup.object({
        name: yup
          .string()
          .trim()
          .required("Informe o nome do treino.")
          .max(255, "Máximo de 255 caracteres."),
        description: yup.string().nullable().notRequired(),
        exercises: yup.array().of(importExerciseSchema),
      }),
    )
    .min(1, "Nenhum treino para importar."),
});
