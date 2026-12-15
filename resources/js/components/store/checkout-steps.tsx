import { Check } from 'lucide-react';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export type CheckoutStep = 1 | 2 | 3;

/**
 * A barra 1-2-3 do /finalizar. Os passos já feitos são botões para voltar a
 * eles; o atual leva `aria-current="step"`; os que faltam só se leem (chega-se
 * lá pelo "Continuar", que valida o passo).
 */
export function CheckoutSteps({
    step,
    onStep,
}: {
    step: CheckoutStep;
    onStep: (step: CheckoutStep) => void;
}) {
    const t = useT();
    const steps: [CheckoutStep, string][] = [
        [1, t('checkout.steps.contact')],
        [2, t('checkout.steps.delivery')],
        [3, t('checkout.steps.payment')],
    ];

    return (
        <nav aria-label={t('checkout.steps.label')}>
            <ol className="flex items-center gap-2 text-sm">
                {steps.map(([number, label]) => {
                    const current = number === step;
                    const done = number < step;
                    const content = (
                        <>
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'flex size-6 shrink-0 items-center justify-center rounded-full border text-xs font-semibold tabular-nums',
                                    current &&
                                        'border-primary bg-primary text-primary-foreground',
                                    done && 'border-primary text-foreground',
                                    !current &&
                                        !done &&
                                        'border-border text-muted-foreground',
                                )}
                            >
                                {done ? <Check className="size-3.5" /> : number}
                            </span>
                            {/* No telemóvel só o nome do passo atual cabe à vista. */}
                            <span
                                className={cn(
                                    current
                                        ? 'font-semibold text-foreground'
                                        : 'sr-only sm:not-sr-only',
                                    done && 'text-foreground',
                                    !current &&
                                        !done &&
                                        'text-muted-foreground',
                                )}
                            >
                                {label}
                            </span>
                        </>
                    );

                    return (
                        <li
                            key={number}
                            aria-current={current ? 'step' : undefined}
                            className="flex items-center gap-2"
                        >
                            {number > 1 && (
                                <span
                                    aria-hidden="true"
                                    className="h-px w-4 shrink-0 bg-border sm:w-8"
                                />
                            )}
                            {done ? (
                                <button
                                    type="button"
                                    onClick={() => onStep(number)}
                                    className="flex items-center gap-2 rounded-md underline-offset-4 hover:underline focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    {content}
                                </button>
                            ) : (
                                <span className="flex items-center gap-2">
                                    {content}
                                </span>
                            )}
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}
