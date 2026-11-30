import { yupResolver } from "@hookform/resolvers/yup";
import {
  AlertTriangle,
  ArrowLeft,
  FileUp,
  Info,
  RotateCcw,
  Save,
  ScanText,
} from "lucide-react";
import { useEffect, useMemo, useState } from "react";
import { useForm } from "react-hook-form";
import toast from "react-hot-toast";
import { useNavigate } from "react-router-dom";
import { useQueryClient } from "@tanstack/react-query";

import PageContainer from "../../../components/common/PageContainer";
import PageTitle from "../../../components/common/PageTitle";
import Spinner from "../../../components/common/Spinner";
import { Field } from "../../../components/forms/Field";
import { Button } from "../../../components/ui/button";
import { Card, CardContent } from "../../../components/ui/card";
import { Dialog, DialogCloseButton } from "../../../components/ui/dialog";
import { Input } from "../../../components/ui/input";
import { Select } from "../../../components/ui/select";
import { cn } from "../../../lib/utils";
import muscleGroupsService from "../../../services/MuscleGroupsService";
import { useWorkoutScope } from "../../../hooks/useWorkoutScope";
import studentsService from "../../../services/StudentsService";
import useAuthStore from "../../../store/authStore";
import workoutsService from "../../../services/WorkoutsService";
import ExercisePicker from "./components/ExercisePicker";
import ImportExerciseRow from "./components/ImportExerciseRow";
import { getTodayISO, importReviewSchema, importUploadSchema } from "./utils";

// Chave do exercício na revisão: "treino.exercício".
const rowKey = (workoutIndex, exerciseIndex) =>
  `${workoutIndex}.${exerciseIndex}`;

// Estado inicial do formulário de revisão a partir da prévia do backend.
function buildReviewDefaults(preview) {
  return {
    start_date: getTodayISO(),
    end_date: "",
    workouts: preview.workouts.map((workout) => ({
      name: workout.name,
      description: workout.description || "",
      exercises: workout.exercises.map((exercise) => {
        const matched = exercise.match?.status === "matched";

        return {
          mode: matched ? "existing" : "new",
          exercise_id: matched ? String(exercise.match.exercise.id) : "",
          new_name: exercise.name,
          new_muscle_group_id: exercise.match?.suggested_muscle_group_id
            ? String(exercise.match.suggested_muscle_group_id)
            : "",
        };
      }),
    })),
  };
}

function buildLinkedMap(preview) {
  const linked = {};
  preview.workouts.forEach((workout, workoutIndex) => {
    workout.exercises.forEach((exercise, exerciseIndex) => {
      if (exercise.match?.status === "matched") {
        linked[rowKey(workoutIndex, exerciseIndex)] = exercise.match.exercise;
      }
    });
  });
  return linked;
}

// Séries como vieram do PDF, sem o texto de origem (só informativo).
// eslint-disable-next-line no-unused-vars
const cleanSeries = (series = []) => series.map(({ source_text, ...rest }) => rest);

// Converte erros do backend (workouts.0.exercises.1.new_exercise.name) para os
// nomes do formulário de revisão (workouts.0.exercises.1.new_name).
const SERVER_FIELD_MAP = {
  "new_exercise.name": "new_name",
  "new_exercise.muscle_group_id": "new_muscle_group_id",
};

function toFormField(serverField) {
  const match = serverField.match(/^(workouts\.\d+\.exercises\.\d+)\.(.+)$/);
  if (!match) return serverField;

  const [, prefix, rest] = match;
  if (SERVER_FIELD_MAP[rest]) return `${prefix}.${SERVER_FIELD_MAP[rest]}`;
  if (rest === "exercise_id") return `${prefix}.exercise_id`;
  return null; // erro de série: exibido no toast
}

/**
 * Importação de planilha em PDF.
 *
 * Atende o personal (escolhe o aluno) e o aluno com autogestão (importa para
 * si mesmo — o backend usa o perfil autenticado). Ver useWorkoutScope.
 */
export default function WorkoutsImport() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const { scope, isStudent, basePath } = useWorkoutScope();
  const authUser = useAuthStore((state) => state.user);

  const [students, setStudents] = useState([]);
  const [muscleGroups, setMuscleGroups] = useState([]);
  const [loadingOptions, setLoadingOptions] = useState(true);

  const [preview, setPreview] = useState(null);
  const [studentId, setStudentId] = useState("");
  const [linked, setLinked] = useState({});
  const [activeWorkout, setActiveWorkout] = useState(0);
  const [pickerTarget, setPickerTarget] = useState(null); // {workoutIndex, exerciseIndex}
  const [saving, setSaving] = useState(false);

  // ── Etapa 1: upload ──────────────────────────────────────────────────────
  const uploadForm = useForm({
    resolver: yupResolver(importUploadSchema),
    // O aluno importa só para si: o schema dispensa a seleção de aluno.
    context: { isStudent },
    defaultValues: { student_profile_id: "", file: undefined },
  });

  // ── Etapa 2: revisão ─────────────────────────────────────────────────────
  const reviewForm = useForm({
    resolver: yupResolver(importReviewSchema),
    defaultValues: { start_date: getTodayISO(), end_date: "", workouts: [] },
  });

  const {
    register,
    handleSubmit,
    reset,
    setValue,
    setError,
    watch,
    formState: { errors },
  } = reviewForm;

  useEffect(() => {
    const load = async () => {
      try {
        const [studentsData, groupsData] = await Promise.all([
          isStudent ? Promise.resolve([]) : studentsService.getAll(),
          muscleGroupsService.getAll(scope),
        ]);
        setStudents(studentsData || []);
        setMuscleGroups(groupsData || []);
      } catch {
        toast.error(
          isStudent
            ? "Não foi possível carregar os grupos musculares."
            : "Não foi possível carregar alunos e grupos musculares.",
        );
      } finally {
        setLoadingOptions(false);
      }
    };

    load();
  }, [isStudent, scope]);

  const watchedWorkouts = watch("workouts");

  const stats = useMemo(() => {
    if (!preview) return null;

    let exercises = 0;
    let linkedCount = 0;
    (watchedWorkouts || []).forEach((workout) => {
      (workout.exercises || []).forEach((exercise) => {
        exercises += 1;
        if (exercise.mode === "existing") linkedCount += 1;
      });
    });

    return {
      workouts: preview.workouts.length,
      exercises,
      linked: linkedCount,
      created: exercises - linkedCount,
    };
  }, [preview, watchedWorkouts]);

  const studentName = useMemo(() => {
    if (isStudent) return authUser?.name || "";
    const student = students.find((item) => String(item.id) === String(studentId));
    return student?.user?.name || "";
  }, [isStudent, authUser, students, studentId]);

  const onPreview = async ({ student_profile_id: student, file }) => {
    try {
      const data = await workoutsService.previewImport(file[0], scope);
      setPreview(data);
      setStudentId(student);
      setLinked(buildLinkedMap(data));
      setActiveWorkout(0);
      reset(buildReviewDefaults(data));

      if (data.warnings?.length) {
        toast("Alguns itens precisam de atenção. Veja os avisos.", { icon: "⚠️" });
      }
    } catch (error) {
      const message =
        error.response?.data?.errors?.file?.[0] ||
        error.response?.data?.message ||
        "Não foi possível ler o PDF.";
      uploadForm.setError("file", { type: "server", message });
    }
  };

  const handleRestart = () => {
    setPreview(null);
    setLinked({});
    setPickerTarget(null);
    uploadForm.reset({ student_profile_id: studentId, file: undefined });
  };

  const handlePickExercise = (exercise) => {
    const { workoutIndex, exerciseIndex } = pickerTarget;
    const base = `workouts.${workoutIndex}.exercises.${exerciseIndex}`;

    setValue(`${base}.mode`, "existing", { shouldDirty: true });
    setValue(`${base}.exercise_id`, String(exercise.id), {
      shouldDirty: true,
      shouldValidate: true,
    });
    setLinked((current) => ({
      ...current,
      [rowKey(workoutIndex, exerciseIndex)]: exercise,
    }));
    setPickerTarget(null);
  };

  const handleSwitchToNew = (workoutIndex, exerciseIndex) => {
    setValue(`workouts.${workoutIndex}.exercises.${exerciseIndex}.mode`, "new", {
      shouldDirty: true,
    });
  };

  const onConfirm = async (data) => {
    const payload = {
      ...(isStudent ? {} : { student_profile_id: Number(studentId) }),
      start_date: data.start_date,
      end_date: data.end_date || null,
      workouts: data.workouts.map((workout, workoutIndex) => ({
        name: workout.name.trim(),
        description: workout.description?.trim() || null,
        exercises: workout.exercises.map((exercise, exerciseIndex) => {
          const source = preview.workouts[workoutIndex].exercises[exerciseIndex];

          return {
            ...(exercise.mode === "existing"
              ? { exercise_id: Number(exercise.exercise_id) }
              : {
                  new_exercise: {
                    name: exercise.new_name.trim(),
                    muscle_group_id: Number(exercise.new_muscle_group_id),
                  },
                }),
            notes: source.notes,
            series: cleanSeries(source.series),
          };
        }),
      })),
    };

    try {
      setSaving(true);
      const result = await workoutsService.confirmImport(payload, scope);

      const details = [
        result.created_exercises
          ? `${result.created_exercises} exercício(s) novo(s) cadastrado(s)`
          : null,
        result.deactivated_workouts
          ? `${result.deactivated_workouts} treino(s) anterior(es) desativado(s)`
          : null,
      ].filter(Boolean);

      toast.success(
        details.length ? `${result.message}. ${details.join(" · ")}.` : result.message,
        { duration: 6000 },
      );
      await queryClient.invalidateQueries({ queryKey: ["workouts"] });
      await queryClient.invalidateQueries({ queryKey: ["exercises"] });
      navigate(basePath);
    } catch (error) {
      const validationErrors = error.response?.data?.errors;
      let firstWorkoutWithError = null;

      if (validationErrors) {
        Object.entries(validationErrors).forEach(([field, messages]) => {
          const formField = toFormField(field);
          if (formField) {
            setError(formField, { type: "server", message: messages[0] });
          }
          const workoutMatch = field.match(/^workouts\.(\d+)\./);
          if (workoutMatch && firstWorkoutWithError === null) {
            firstWorkoutWithError = Number(workoutMatch[1]);
          }
        });
      }

      if (firstWorkoutWithError !== null) setActiveWorkout(firstWorkoutWithError);

      toast.error(
        error.response?.data?.message || "Não foi possível importar os treinos.",
      );
    } finally {
      setSaving(false);
    }
  };

  // Ao falhar a validação local, abre o primeiro treino com erro.
  const onInvalid = (formErrors) => {
    const index = (formErrors.workouts || []).findIndex(Boolean);
    if (index >= 0) setActiveWorkout(index);
    toast.error("Revise os campos destacados antes de importar.");
  };

  const pickerExcludedIds = pickerTarget
    ? (watchedWorkouts?.[pickerTarget.workoutIndex]?.exercises || [])
        .filter((item) => item.mode === "existing" && item.exercise_id)
        .map((item) => item.exercise_id)
    : [];

  return (
    <PageContainer>
      <div className="mb-6 flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
        <PageTitle
          eyebrow="Importação"
          title="Importar planilha em PDF"
          description={
            isStudent
              ? "Envie a sua planilha de treino. Os treinos são lidos, você revisa os exercícios e só então eles entram na sua ficha."
              : "Envie a planilha de treino do aluno. Os treinos são lidos, você revisa os exercícios e só então eles são gravados."
          }
        />

        <Button
          variant="outline"
          className="w-full md:mt-8 md:w-auto"
          onClick={() => navigate(basePath)}
        >
          <ArrowLeft className="h-4 w-4" />
          Voltar à lista
        </Button>
      </div>

      {!preview ? (
        <Card className="relative overflow-hidden border-border/70 bg-card">
          <div aria-hidden="true" className="h-1.5 bg-primary" />
          <div
            aria-hidden="true"
            className="pointer-events-none absolute right-0 top-0 h-44 w-44 opacity-[0.06] [background-image:repeating-linear-gradient(135deg,var(--color-primary)_0,var(--color-primary)_3px,transparent_3px,transparent_11px)]"
          />

          <CardContent className="px-6 py-6 sm:px-8">
            <form
              onSubmit={uploadForm.handleSubmit(onPreview)}
              className="space-y-6"
            >
              <h2 className="flex items-center gap-2 text-sm font-bold uppercase tracking-[0.14em] text-foreground">
                <FileUp className="h-4 w-4 text-primary" aria-hidden="true" />
                Planilha
              </h2>

              <div className="grid gap-6 md:grid-cols-2">
                {!isStudent ? (
                  <Field
                    label="Aluno"
                    htmlFor="student_profile_id"
                    error={uploadForm.formState.errors.student_profile_id?.message}
                  >
                    <Select
                      id="student_profile_id"
                      disabled={loadingOptions}
                      {...uploadForm.register("student_profile_id")}
                    >
                      <option value="">
                        {loadingOptions ? "Carregando..." : "Selecione"}
                      </option>
                      {students.map((student) => (
                        <option key={student.id} value={student.id}>
                          {student.user?.name || `Aluno #${student.id}`}
                        </option>
                      ))}
                    </Select>
                  </Field>
                ) : null}

                <Field
                  label="Arquivo PDF"
                  htmlFor="file"
                  hint="Modelo suportado: planilhas LK Treinamento Personalizado."
                  error={uploadForm.formState.errors.file?.message}
                >
                  <Input
                    id="file"
                    type="file"
                    accept="application/pdf,.pdf"
                    className="cursor-pointer file:mr-3 file:rounded-md file:border-0 file:bg-primary/15 file:px-3 file:py-1 file:text-sm file:font-medium file:text-primary"
                    {...uploadForm.register("file")}
                  />
                </Field>
              </div>

              <div className="flex justify-end border-t border-border/80 pt-6">
                <Button
                  type="submit"
                  disabled={uploadForm.formState.isSubmitting}
                  className="w-full md:w-auto"
                >
                  {uploadForm.formState.isSubmitting ? (
                    <Spinner className="h-4 w-4" />
                  ) : (
                    <ScanText className="h-4 w-4" />
                  )}
                  {uploadForm.formState.isSubmitting ? "Lendo PDF..." : "Ler planilha"}
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>
      ) : (
        <form onSubmit={handleSubmit(onConfirm, onInvalid)} className="space-y-6">
          <Card className="relative overflow-hidden border-border/70 bg-card">
            <div aria-hidden="true" className="h-1.5 bg-primary" />
            <CardContent className="space-y-6 px-6 py-6 sm:px-8">
              <div className="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
                <div>
                  <p className="font-mono text-[10px] uppercase tracking-[0.22em] text-muted-foreground">
                    Aluno
                  </p>
                  <p className="text-lg font-semibold text-foreground">
                    {studentName || "—"}
                  </p>
                </div>

                <dl className="grid grid-cols-4 gap-4 text-center">
                  {[
                    ["Treinos", stats.workouts],
                    ["Exercícios", stats.exercises],
                    ["Vinculados", stats.linked],
                    ["Novos", stats.created],
                  ].map(([label, value]) => (
                    <div key={label}>
                      <dd className="font-mono text-2xl font-bold text-foreground">
                        {value}
                      </dd>
                      <dt className="font-mono text-[10px] uppercase tracking-[0.22em] text-muted-foreground">
                        {label}
                      </dt>
                    </div>
                  ))}
                </dl>
              </div>

              <div className="grid gap-6 border-t border-border/80 pt-6 md:grid-cols-2">
                <Field
                  label="Data de início"
                  htmlFor="start_date"
                  error={errors.start_date?.message}
                >
                  <Input id="start_date" type="date" {...register("start_date")} />
                </Field>
                <Field
                  label="Data de término"
                  htmlFor="end_date"
                  error={errors.end_date?.message}
                >
                  <Input id="end_date" type="date" {...register("end_date")} />
                </Field>
              </div>

              <div className="flex gap-3 rounded-xl border border-border bg-surface/60 p-4">
                <Info
                  className="mt-0.5 h-4 w-4 shrink-0 text-primary"
                  aria-hidden="true"
                />
                <p className="text-sm text-foreground">
                  Ao importar,{" "}
                  <strong>
                    {isStudent
                      ? "todos os seus treinos ativos serão desativados"
                      : "todos os treinos ativos do aluno serão desativados"}
                  </strong>{" "}
                  e apenas os treinos desta planilha ficarão ativos. Os treinos
                  antigos não são excluídos e continuam no histórico.
                </p>
              </div>

              {preview.warnings?.length ? (
                <div className="flex gap-3 rounded-xl border border-destructive/40 bg-destructive/10 p-4">
                  <AlertTriangle
                    className="mt-0.5 h-4 w-4 shrink-0 text-destructive"
                    aria-hidden="true"
                  />
                  <ul className="space-y-1 text-sm text-foreground">
                    {preview.warnings.map((warning) => (
                      <li key={warning}>{warning}</li>
                    ))}
                  </ul>
                </div>
              ) : null}
            </CardContent>
          </Card>

          <Card className="relative overflow-hidden border-border/70 bg-card">
            <div aria-hidden="true" className="h-1.5 bg-primary" />
            <CardContent className="space-y-6 px-6 py-6 sm:px-8">
              {/* Abas dos treinos */}
              <div
                role="tablist"
                aria-label="Treinos da planilha"
                className="flex gap-2 overflow-x-auto pb-1"
              >
                {preview.workouts.map((workout, index) => {
                  const hasError = Boolean(errors.workouts?.[index]);
                  const isActive = index === activeWorkout;

                  return (
                    <button
                      key={workout.letter + index}
                      type="button"
                      role="tab"
                      aria-selected={isActive}
                      onClick={() => setActiveWorkout(index)}
                      className={cn(
                        "relative flex shrink-0 items-center gap-2 rounded-lg border px-4 py-2 text-sm font-semibold transition-colors",
                        isActive
                          ? "border-primary bg-primary/15 text-primary"
                          : "border-border bg-surface/60 text-muted-foreground hover:text-foreground",
                      )}
                    >
                      <span className="font-mono">{workout.letter}</span>
                      <span className="font-mono text-xs font-normal">
                        {workout.exercises.length} ex.
                      </span>
                      {hasError ? (
                        <span
                          aria-label="Contém erros"
                          className="h-2 w-2 rounded-full bg-destructive"
                        />
                      ) : null}
                    </button>
                  );
                })}
              </div>

              {preview.workouts.map((workout, workoutIndex) => (
                <section
                  key={workout.letter + workoutIndex}
                  role="tabpanel"
                  hidden={workoutIndex !== activeWorkout}
                  className="space-y-5"
                >
                  <div className="grid gap-6 md:grid-cols-2">
                    <Field
                      label="Nome do treino"
                      htmlFor={`workouts.${workoutIndex}.name`}
                      error={errors.workouts?.[workoutIndex]?.name?.message}
                    >
                      <Input
                        id={`workouts.${workoutIndex}.name`}
                        {...register(`workouts.${workoutIndex}.name`)}
                      />
                    </Field>
                    <Field
                      label="Descrição"
                      htmlFor={`workouts.${workoutIndex}.description`}
                    >
                      <Input
                        id={`workouts.${workoutIndex}.description`}
                        {...register(`workouts.${workoutIndex}.description`)}
                      />
                    </Field>
                  </div>

                  <ul className="space-y-3">
                    {workout.exercises.map((exercise, exerciseIndex) => (
                      <ImportExerciseRow
                        key={exercise.code}
                        exercise={exercise}
                        fieldName={`workouts.${workoutIndex}.exercises.${exerciseIndex}`}
                        mode={
                          watchedWorkouts?.[workoutIndex]?.exercises?.[exerciseIndex]
                            ?.mode
                        }
                        linkedExercise={linked[rowKey(workoutIndex, exerciseIndex)]}
                        register={register}
                        errors={
                          errors.workouts?.[workoutIndex]?.exercises?.[exerciseIndex]
                        }
                        muscleGroups={muscleGroups}
                        onPickExisting={() =>
                          setPickerTarget({ workoutIndex, exerciseIndex })
                        }
                        onSwitchToNew={() =>
                          handleSwitchToNew(workoutIndex, exerciseIndex)
                        }
                      />
                    ))}
                  </ul>
                </section>
              ))}
            </CardContent>
          </Card>

          <div className="flex flex-col gap-3 md:flex-row md:justify-end">
            <Button type="button" variant="outline" onClick={handleRestart}>
              <RotateCcw className="h-4 w-4" />
              Enviar outro PDF
            </Button>
            <Button type="submit" disabled={saving}>
              {saving ? <Spinner className="h-4 w-4" /> : <Save className="h-4 w-4" />}
              {saving
                ? "Importando..."
                : `Importar ${stats.workouts} ${stats.workouts === 1 ? "treino" : "treinos"}`}
            </Button>
          </div>
        </form>
      )}

      <Dialog
        open={Boolean(pickerTarget)}
        onClose={() => setPickerTarget(null)}
        className="max-w-2xl"
      >
        <DialogCloseButton onClick={() => setPickerTarget(null)} />
        <div className="space-y-4 p-6">
          <div className="pr-8">
            <h2 className="text-lg font-semibold text-foreground">
              Vincular a um exercício do catálogo
            </h2>
            {pickerTarget ? (
              <p className="text-sm text-muted-foreground">
                Na planilha:{" "}
                <span className="font-medium text-foreground">
                  {
                    preview?.workouts[pickerTarget.workoutIndex]?.exercises[
                      pickerTarget.exerciseIndex
                    ]?.source_name
                  }
                </span>
              </p>
            ) : null}
          </div>
          {pickerTarget ? (
            <ExercisePicker
              scope={scope}
              addedIds={pickerExcludedIds}
              onAdd={handlePickExercise}
              actionLabel="Selecionar"
              addedLabel="Já no treino"
            />
          ) : null}
        </div>
      </Dialog>
    </PageContainer>
  );
}
