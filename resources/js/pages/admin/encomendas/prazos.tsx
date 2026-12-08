import { Head, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { Panel } from '@/components/admin/panel';
import { Button } from '@/components/ui/button';
import { index, show } from '@/routes/admin/encomendas';
import type { Paginated } from '@/types/pagination';

type Row = {
    id: number;
    number: string;
    promisedOn: string;
    plannedFinish: string | null;
    state: string;
};

const labels: Record<string, string> = {
    late: 'Em atraso',
    risk: 'Em risco',
    unplanned: 'Planeamento por completar',
    on_track: 'Dentro do prazo',
};

export default function OrderDeadlines({ orders }: { orders: Paginated<Row> }) {
    return (
        <div className="space-y-4 p-4">
            <Head title="Prazos de expedição" />
            <PageHeader
                title="Prazos de expedição"
                description="Encomendas abertas, ordenadas pela data prometida."
            >
                <Button asChild variant="outline">
                    <Link href={index()}>Encomendas</Link>
                </Button>
            </PageHeader>
            <Panel title="Fila por prazo">
                {orders.data.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        Ainda não há encomendas abertas com prazo.
                    </p>
                )}
                <ul className="divide-y">
                    {orders.data.map((row) => (
                        <li
                            key={row.id}
                            className="grid gap-1 py-3 text-sm sm:grid-cols-4"
                        >
                            <Link
                                className="font-medium underline underline-offset-4"
                                href={show(row.id)}
                            >
                                {row.number}
                            </Link>
                            <span>Expedir até {row.promisedOn}</span>
                            <span
                                className={
                                    row.state === 'late' || row.state === 'risk'
                                        ? 'font-medium text-destructive'
                                        : 'text-muted-foreground'
                                }
                            >
                                {labels[row.state]}
                            </span>
                            {row.plannedFinish && (
                                <span className="text-muted-foreground">
                                    Fim planeado {row.plannedFinish}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
                <Pagination page={orders} noun="encomendas" />
            </Panel>
        </div>
    );
}
