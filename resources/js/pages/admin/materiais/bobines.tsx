import { Head, Link, useForm } from '@inertiajs/react';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index } from '@/routes/admin/materiais';
import { store } from '@/routes/admin/materiais/bobines';

type Material = {
    id: number;
    name: string;
    colors: { id: number; name: string }[];
};
type Spool = {
    id: number;
    label: string;
    material: string;
    color: string;
    initialGrams: number;
    remainingGrams: number;
    reservedGrams: number;
    availableGrams: number;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-2 text-sm';

export default function FilamentSpools({
    materials,
    spools,
}: {
    materials: Material[];
    spools: Spool[];
}) {
    const form = useForm({
        material_id: '',
        color_id: '',
        label: '',
        grams: '',
    });
    const colors =
        materials.find(
            (material) => String(material.id) === form.data.material_id,
        )?.colors ?? [];

    return (
        <div className="space-y-4 p-4">
            <Head title="Bobines de filamento" />
            <PageHeader title="Bobines de filamento">
                <Button asChild variant="outline">
                    <Link href={index()}>Materiais</Link>
                </Button>
            </PageHeader>
            <Panel
                title="Registar bobine"
                description="Indica o peso de filamento disponível, sem o peso da bobine."
            >
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(store().url, {
                            preserveScroll: true,
                            onSuccess: () => form.reset('label', 'grams'),
                        });
                    }}
                >
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="grid gap-1">
                            <Label htmlFor="spool-material">Material</Label>
                            <select
                                className={selectClass}
                                id="spool-material"
                                value={form.data.material_id}
                                required
                                onChange={(event) =>
                                    form.setData((current) => ({
                                        ...current,
                                        material_id: event.target.value,
                                        color_id: '',
                                    }))
                                }
                            >
                                <option value="">Selecionar</option>
                                {materials.map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="spool-color">Cor</Label>
                            <select
                                className={selectClass}
                                id="spool-color"
                                value={form.data.color_id}
                                required
                                onChange={(event) =>
                                    form.setData('color_id', event.target.value)
                                }
                            >
                                <option value="">Selecionar</option>
                                {colors.map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="spool-label">Identificação</Label>
                            <Input
                                id="spool-label"
                                value={form.data.label}
                                required
                                maxLength={80}
                                onChange={(event) =>
                                    form.setData('label', event.target.value)
                                }
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="spool-weight">
                                Filamento disponível (g)
                            </Label>
                            <Input
                                id="spool-weight"
                                type="number"
                                min={1}
                                max={30000}
                                value={form.data.grams}
                                required
                                onChange={(event) =>
                                    form.setData('grams', event.target.value)
                                }
                            />
                        </div>
                    </div>
                    <InputError message={Object.values(form.errors)[0]} />
                    <Button
                        type="submit"
                        className="w-fit rounded-full"
                        disabled={form.processing}
                    >
                        Adicionar bobine
                    </Button>
                </form>
            </Panel>
            <Panel title="Inventário por bobine">
                {spools.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        Ainda não há bobines registadas por peso.
                    </p>
                )}
                <ul className="divide-y">
                    {spools.map((spool) => (
                        <li
                            key={spool.id}
                            className="grid gap-1 py-3 text-sm sm:grid-cols-3"
                        >
                            <span className="font-medium">
                                {spool.label} · {spool.material} · {spool.color}
                            </span>
                            <span>
                                {spool.remainingGrams} / {spool.initialGrams} g
                                restantes
                            </span>
                            <span
                                className={
                                    spool.availableGrams < 0
                                        ? 'font-medium text-destructive'
                                        : 'text-muted-foreground'
                                }
                            >
                                {spool.availableGrams} g livres ·{' '}
                                {spool.reservedGrams} g planeados
                            </span>
                        </li>
                    ))}
                </ul>
            </Panel>
        </div>
    );
}
