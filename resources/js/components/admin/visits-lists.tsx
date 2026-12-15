import type { ReactNode } from 'react';
import { Panel } from '@/components/admin/panel';

export type RankedRow = {
    key: string;
    label: ReactNode;
    value: number;
};

type Props = {
    title: string;
    description?: string;
    /** Cabeçalho da coluna dos números ("Entradas", "Vistas"…). */
    unit: string;
    rows: RankedRow[];
    empty?: string;
};

/** Um número inteiro à portuguesa ("1 200"). */
export function formatCount(value: number): string {
    return value.toLocaleString('pt-PT');
}

/**
 * Uma lista ordenada com a barra de proporção por baixo de cada linha. A
 * barra é só contexto: o número exato está sempre à direita.
 */
export function RankedList({
    title,
    description,
    unit,
    rows,
    empty = 'Ainda sem dados neste período.',
}: Props) {
    const max = Math.max(...rows.map((row) => row.value), 1);

    return (
        <Panel
            title={title}
            description={description}
            aside={<span className="text-muted-foreground">{unit}</span>}
        >
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">{empty}</p>
            ) : (
                <ul className="flex flex-col gap-3 text-sm">
                    {rows.map((row) => (
                        <li key={row.key} className="flex flex-col gap-1">
                            <div className="flex items-baseline justify-between gap-3">
                                <span className="min-w-0 truncate">
                                    {row.label}
                                </span>
                                <span className="flex-none tabular-nums">
                                    {formatCount(row.value)}
                                </span>
                            </div>
                            <span
                                aria-hidden
                                className="h-1 rounded-full bg-secondary-hover"
                                style={{ width: `${(row.value / max) * 100}%` }}
                            />
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}
