import { Minus, Plus } from "lucide-react";
import { Controller } from "react-hook-form";

import { cn } from "../../../../lib/utils";
import { hasValue } from "../../utils/workoutCheckin";

const WEIGHT_STEP = 2.5;

const roundTo = (value, precision) => {
  const factor = 10 ** precision;
  return Math.round(value * factor) / factor;
};

/** Botão −/+ da sub-carga: 44px de alvo, mesma geometria do CheckinSet. */
function BlockStep({ icon: Icon, label, onClick }) {
  return (
    <button
      type="button"
      tabIndex={-1}
      aria-label={label}
      onClick={onClick}
      className="flex h-11 w-11 shrink-0 items-center justify-center border-2 border-foreground text-foreground transition-colors duration-150 hover:bg-foreground hover:text-background active:scale-90"
    >
      <Icon className="h-4 w-4" strokeWidth={2.5} aria-hidden="true" />
    </button>
  );
}

/**
 * Sub-cargas de uma série em blocos (Cluster 4x4x4, Muscle Round 6x6, Rest
 * Pause 10+10): uma linha por bloco, cada uma com a carga e as reps feitas.
 *
 * A série continua sendo UMA série — os blocos são as mini-séries dentro dela.
 * Mudar a carga de um bloco arrasta os blocos seguintes que tinham a mesma
 * carga (como entre séries, ver Workout.handleWeightChange); um drop já anotado
 * num bloco seguinte fica como está.
 */
export default function CheckinBlocks({
  base,
  control,
  plannedBlocks = [],
  onWeightChange,
}) {
  return (
    <div className="mt-5">
      <div className="flex items-baseline justify-between gap-3">
        <p className="text-muted-foreground ficha-label">Sub-cargas</p>
        <p className="text-muted-foreground ficha-label">
          {plannedBlocks.length} blocos
        </p>
      </div>

      <ol className="mt-2 divide-y divide-border border-y border-border">
        {plannedBlocks.map((planned, blockIndex) => {
          const name = `${base}.blocks.${blockIndex}`;
          const number = blockIndex + 1;

          return (
            <li key={name} className="py-3">
              <div className="mb-2 flex items-baseline justify-between gap-3">
                <span className="text-[11px] font-semibold uppercase tracking-[0.16em] ficha-mono">
                  Bloco {number}
                </span>
                {hasValue(planned?.repetitions) ? (
                  <span className="text-[11px] text-muted-foreground ficha-mono">
                    alvo {planned.repetitions} reps
                  </span>
                ) : null}
              </div>

              <div className="flex items-center gap-2">
                <Controller
                  control={control}
                  name={`${name}.weight`}
                  render={({ field, fieldState }) => {
                    const change = (next) => {
                      onWeightChange?.(blockIndex, field.value, next);
                      field.onChange(next);
                    };

                    const step = (direction) => {
                      const raw = hasValue(field.value)
                        ? Number(field.value)
                        : 0;
                      const current = Number.isNaN(raw) ? 0 : raw;
                      change(
                        String(
                          roundTo(
                            Math.max(0, current + direction * WEIGHT_STEP),
                            2,
                          ),
                        ),
                      );
                    };

                    return (
                      <>
                        <BlockStep
                          icon={Minus}
                          label={`Diminuir 2,5 quilos no bloco ${number}`}
                          onClick={() => step(-1)}
                        />
                        <label className="flex min-w-0 flex-1 items-baseline gap-1 border-b-2 border-foreground/30 px-1 focus-within:border-foreground">
                          <span className="sr-only">
                            Carga do bloco {number}
                          </span>
                          <input
                            name={field.name}
                            value={field.value ?? ""}
                            onChange={(event) =>
                              change(event.target.value.replace(",", "."))
                            }
                            onBlur={field.onBlur}
                            inputMode="decimal"
                            placeholder="—"
                            aria-invalid={fieldState.invalid || undefined}
                            className={cn(
                              "w-full min-w-0 border-0 bg-transparent p-0 text-right text-[1.75rem] leading-none text-foreground outline-none ficha-display placeholder:text-foreground/20",
                              fieldState.invalid && "text-destructive",
                            )}
                          />
                          <span className="shrink-0 text-xs font-semibold ficha-mono">
                            kg
                          </span>
                        </label>
                        <BlockStep
                          icon={Plus}
                          label={`Aumentar 2,5 quilos no bloco ${number}`}
                          onClick={() => step(1)}
                        />
                      </>
                    );
                  }}
                />

                <span
                  aria-hidden="true"
                  className="shrink-0 px-0.5 text-muted-foreground ficha-mono"
                >
                  ×
                </span>

                <Controller
                  control={control}
                  name={`${name}.repetitions`}
                  render={({ field, fieldState }) => (
                    <label className="flex w-16 shrink-0 items-baseline gap-1 border-b-2 border-foreground/30 px-1 focus-within:border-foreground">
                      <span className="sr-only">
                        Repetições do bloco {number}
                      </span>
                      <input
                        name={field.name}
                        value={field.value ?? ""}
                        onChange={(event) =>
                          field.onChange(event.target.value.replace(/\D/g, ""))
                        }
                        onBlur={field.onBlur}
                        inputMode="numeric"
                        placeholder={
                          hasValue(planned?.repetitions)
                            ? String(planned.repetitions)
                            : "—"
                        }
                        aria-invalid={fieldState.invalid || undefined}
                        className={cn(
                          "w-full min-w-0 border-0 bg-transparent p-0 text-right text-[1.75rem] leading-none text-foreground outline-none ficha-display placeholder:text-foreground/20",
                          fieldState.invalid && "text-destructive",
                        )}
                      />
                    </label>
                  )}
                />
              </div>
            </li>
          );
        })}
      </ol>
    </div>
  );
}
