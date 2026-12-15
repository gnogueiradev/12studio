import { cn } from '@/lib/utils';
import type { VisitDay } from '@/types/visits';

type Props = {
    days: VisitDay[];
};

/** Fatia mínima visível: sem isto um dia a zero desaparecia do eixo. */
const FLOOR_PERCENT = 2;

/** "2026-12-15" → "15 dez". */
function shortDate(day: string): string {
    const [year, month, date] = day.split('-').map(Number);

    return new Intl.DateTimeFormat('pt-PT', {
        day: 'numeric',
        month: 'short',
        timeZone: 'UTC',
    })
        .format(new Date(Date.UTC(year, month - 1, date)))
        .replace('.', '');
}

/**
 * As entradas por dia em barras de CSS, no estilo do gráfico de vendas por
 * semana: sem biblioteca, cada barra leva o valor no `title` e no
 * `aria-label`. O último dia (hoje) sai a dourado.
 */
export function VisitsChart({ days }: Props) {
    const max = Math.max(...days.map((day) => day.entries), 1);
    const last = days.length - 1;

    return (
        <>
            <div
                className={cn(
                    'flex h-32 items-end',
                    days.length > 30 ? 'gap-px' : 'gap-1',
                )}
            >
                {days.map((day, index) => (
                    <span
                        key={day.day}
                        title={`${shortDate(day.day)} · ${day.entries}`}
                        aria-label={`${shortDate(day.day)}: ${
                            day.entries === 1
                                ? '1 entrada'
                                : `${day.entries} entradas`
                        }`}
                        className={cn(
                            'flex-1 rounded-t-sm',
                            index === last ? 'bg-gold' : 'bg-secondary-hover',
                        )}
                        style={{
                            height: `${Math.max(FLOOR_PERCENT, (day.entries / max) * 100)}%`,
                        }}
                    />
                ))}
            </div>
            <div className="mt-2 flex justify-between text-xs text-muted-foreground">
                <span>{shortDate(days[0].day)}</span>
                <span>{shortDate(days[last].day)}</span>
            </div>
        </>
    );
}
