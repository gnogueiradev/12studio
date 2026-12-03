import { Panel } from '@/components/admin/panel';
import type { AbTestResults, AbVariantResults } from '@/types/newsletter';

type Props = {
    test: AbTestResults;
};

/** A taxa de 0 a 1 em percentagem, com vírgula ("12,5 %"). */
function percent(rate: number): string {
    return `${(rate * 100).toLocaleString('pt-PT', {
        maximumFractionDigits: 1,
    })} %`;
}

function Variant({
    name,
    subject,
    results,
    won,
}: {
    name: 'A' | 'B';
    subject: string;
    results: AbVariantResults;
    won: boolean;
}) {
    return (
        <div className="grid gap-1 rounded-md border border-border/60 p-3">
            <p className="text-sm font-medium">
                Assunto {name}
                {won && (
                    <span className="ml-2 rounded-full bg-primary/10 px-2 py-0.5 text-xs text-primary">
                        Vencedor
                    </span>
                )}
            </p>
            <p className="text-sm break-words text-muted-foreground">
                {subject}
            </p>
            <dl className="mt-1 grid grid-cols-3 gap-2 text-sm tabular-nums">
                <div>
                    <dt className="text-xs text-muted-foreground">Enviados</dt>
                    <dd className="font-medium">{results.sent}</dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Clicaram</dt>
                    <dd className="font-medium">{results.clickers}</dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">Taxa</dt>
                    <dd className="font-medium">{percent(results.rate)}</dd>
                </div>
            </dl>
        </div>
    );
}

/**
 * O teste A/B do assunto de uma campanha que já saiu: cada assunto com os
 * enviados, as pessoas que clicaram e a taxa, e o vencedor depois da decisão.
 */
export function AbTestResultsPanel({ test }: Props) {
    return (
        <Panel
            title="Teste A/B"
            description={
                test.winner === null
                    ? `${test.share} % da audiência recebe o teste; passadas ${test.waitHours} h escolhe-se o assunto com mais pessoas a clicar e o resto da audiência recebe esse.`
                    : `Decidido${
                          test.decidedAt === null ? '' : ` a ${test.decidedAt}`
                      }: o resto da audiência recebeu o assunto ${test.winner}.`
            }
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <Variant
                    name="A"
                    subject={test.subjectA}
                    results={test.a}
                    won={test.winner === 'A'}
                />
                <Variant
                    name="B"
                    subject={test.subjectB}
                    results={test.b}
                    won={test.winner === 'B'}
                />
            </div>
        </Panel>
    );
}
