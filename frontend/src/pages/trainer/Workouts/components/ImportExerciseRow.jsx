import { ChevronDown, Link2, Plus, Replace, Sparkles } from "lucide-react";
import { useState } from "react";

import { Field } from "../../../../components/forms/Field";
import { Button } from "../../../../components/ui/button";
import { Input } from "../../../../components/ui/input";
import { Select } from "../../../../components/ui/select";
import { cn } from "../../../../lib/utils";

const TYPE_ABBR = { Aquecimento: "AQ", Reconhecimento: "RC", Válida: "V" };

const TYPE_DOT = {
  Aquecimento: "bg-muted-foreground/50",
  Reconhecimento: "bg-secondary",
  Válida: "bg-primary",
};

// "1 AQ · 2 RC · 3 V" na ordem em que os tipos aparecem.
function summarizeSeries(series = []) {
  const counts = series.reduce((acc, item) => {
    acc[item.type] = (acc[item.type] || 0) + 1;
    return acc;
  }, {});

  return Object.keys(TYPE_ABBR)
    .filter((type) => counts[type])
    .map((type) => `${counts[type]} ${TYPE_ABBR[type]}`)
    .join(" · ");
}

function techniquesOf(series = []) {
  return [
    ...new Set(series.map((item) => item.advanced_technique).filter(Boolean)),
  ];
}

/**
 * Um exercício lido do PDF na tela de revisão da importação.
 *
 * Mostra o nome original da planilha, o resumo das séries reconhecidas e o
 * vínculo com o catálogo: exercício existente (trocável) ou novo exercício a
 * ser cadastrado na confirmação (nome e grupo muscular editáveis).
 */
export default function ImportExerciseRow({
  exercise,
  fieldName,
  mode,
  linkedExercise,
  register,
  errors,
  muscleGroups,
  onPickExisting,
  onSwitchToNew,
}) {
  const [showSeries, setShowSeries] = useState(false);
  const techniques = techniquesOf(exercise.series);
  const isNew = mode === "new";

  return (
    <li className="relative overflow-hidden rounded-xl border border-border bg-surface/60 p-4 pl-6 transition-colors hover:border-primary/40">
      <span
        aria-hidden="true"
        className={cn(
          "absolute inset-y-0 left-0 w-1",
          isNew ? "bg-secondary/70" : "bg-primary/70",
        )}
      />

      <div className="grid gap-4 lg:grid-cols-12">
        {/* PDF */}
        <div className="lg:col-span-5">
          <div className="flex items-start gap-3">
            <span className="mt-0.5 font-mono text-xs font-bold text-primary">
              {exercise.code}
            </span>
            <div className="min-w-0 space-y-1.5">
              <p className="font-semibold leading-tight text-foreground">
                {exercise.source_name}
              </p>
              <div className="flex flex-wrap items-center gap-1.5">
                <span className="font-mono text-[11px] uppercase tracking-[0.14em] text-muted-foreground">
                  {summarizeSeries(exercise.series) || "Sem séries"}
                </span>
                {techniques.map((technique) => (
                  <span
                    key={technique}
                    className="rounded bg-primary/12 px-1.5 py-0.5 text-[11px] font-medium text-primary"
                  >
                    {technique}
                  </span>
                ))}
              </div>
              <button
                type="button"
                onClick={() => setShowSeries((current) => !current)}
                className="inline-flex items-center gap-1 text-xs text-muted-foreground transition-colors hover:text-foreground"
              >
                <ChevronDown
                  className={cn(
                    "h-3.5 w-3.5 transition-transform",
                    showSeries && "rotate-180",
                  )}
                />
                {showSeries ? "Ocultar séries" : "Ver séries e observações"}
              </button>
            </div>
          </div>
        </div>

        {/* Vínculo com o catálogo */}
        <div className="space-y-3 lg:col-span-7 lg:border-l lg:border-border/60 lg:pl-5">
          {isNew ? (
            <>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-[0.14em] text-secondary-foreground">
                  <Sparkles className="h-3.5 w-3.5" aria-hidden="true" />
                  Novo exercício
                </span>
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={onPickExisting}
                >
                  <Link2 className="h-4 w-4" />
                  Vincular a existente
                </Button>
              </div>

              <div className="grid gap-3 sm:grid-cols-2">
                <Field
                  label="Nome no catálogo"
                  htmlFor={`${fieldName}.new_name`}
                  error={errors?.new_name?.message}
                >
                  <Input
                    id={`${fieldName}.new_name`}
                    {...register(`${fieldName}.new_name`)}
                  />
                </Field>
                <Field
                  label="Grupo muscular"
                  htmlFor={`${fieldName}.new_muscle_group_id`}
                  error={errors?.new_muscle_group_id?.message}
                >
                  <Select
                    id={`${fieldName}.new_muscle_group_id`}
                    {...register(`${fieldName}.new_muscle_group_id`)}
                  >
                    <option value="">Selecione</option>
                    {muscleGroups.map((group) => (
                      <option key={group.id} value={group.id}>
                        {group.name}
                      </option>
                    ))}
                  </Select>
                </Field>
              </div>
            </>
          ) : (
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="min-w-0">
                <span className="inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-[0.14em] text-primary">
                  <Link2 className="h-3.5 w-3.5" aria-hidden="true" />
                  Vinculado
                </span>
                <p className="mt-1 font-medium text-foreground">
                  {linkedExercise?.name || "Exercício selecionado"}
                </p>
                {linkedExercise?.muscle_group?.name ? (
                  <p className="text-xs text-muted-foreground">
                    {linkedExercise.muscle_group.name}
                  </p>
                ) : null}
                {errors?.exercise_id?.message ? (
                  <p className="mt-1 text-sm text-destructive">
                    {errors.exercise_id.message}
                  </p>
                ) : null}
              </div>
              <div className="flex flex-wrap gap-2">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={onPickExisting}
                >
                  <Replace className="h-4 w-4" />
                  Trocar
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={onSwitchToNew}
                >
                  <Plus className="h-4 w-4" />
                  Cadastrar como novo
                </Button>
              </div>
            </div>
          )}
        </div>
      </div>

      {showSeries ? (
        <div className="mt-4 grid gap-4 border-t border-border/60 pt-4 md:grid-cols-2">
          <div>
            <p className="mb-2 font-mono text-[10px] uppercase tracking-[0.22em] text-muted-foreground">
              Séries
            </p>
            <ol className="space-y-1.5">
              {exercise.series.map((item) => (
                <li
                  key={item.order}
                  className="flex items-start gap-2 text-sm text-foreground"
                >
                  <span
                    className={cn(
                      "mt-1.5 h-2 w-2 shrink-0 rounded-full",
                      TYPE_DOT[item.type] || "bg-primary",
                    )}
                  />
                  <span>
                    <span className="font-semibold">{item.type}</span>
                    {item.repetitions ? (
                      <span className="font-mono"> — {item.repetitions} reps</span>
                    ) : null}
                    {item.rir ? (
                      <span className="font-mono text-muted-foreground">
                        {" "}
                        ({item.rir === "FALHA" ? "Falha" : `${item.rir} RIR`})
                      </span>
                    ) : null}
                    {item.advanced_technique ? (
                      <span className="text-primary"> · {item.advanced_technique}</span>
                    ) : null}
                    {item.notes ? (
                      <span className="block text-xs italic text-muted-foreground">
                        {item.notes}
                      </span>
                    ) : null}
                  </span>
                </li>
              ))}
            </ol>
            {exercise.series[0]?.cadence ? (
              <p className="mt-2 font-mono text-xs text-muted-foreground">
                Cadência: {exercise.series[0].cadence}
              </p>
            ) : null}
          </div>
          <div>
            <p className="mb-2 font-mono text-[10px] uppercase tracking-[0.22em] text-muted-foreground">
              Observações
            </p>
            <p className="text-sm leading-6 text-foreground">
              {exercise.notes || "Nenhuma observação."}
            </p>
          </div>
        </div>
      ) : null}
    </li>
  );
}
