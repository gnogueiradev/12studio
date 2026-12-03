import { ImageField } from '@/components/admin/montra/media-picker';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type BrandForm = {
    name: string;
    tagline: string;
};

type Props = {
    /** O que está gravado: o rodapé de exemplo cai para ele com o nome vazio. */
    brand: BrandForm;
    data: BrandForm;
    errors: Partial<Record<keyof BrandForm, string>>;
    onChange: (key: keyof BrandForm, value: string) => void;
    /**
     * O logotipo (o do tema da montra). Só o dono o muda: para os outros, o
     * campo não aparece.
     */
    logo?: {
        value: number | null;
        preview: string | null;
        error?: string;
        onChange: (id: number | null, src: string | null) => void;
    };
};

/**
 * O nome da loja e a frase do rodapé. Tudo o que o cliente vê com o nome da
 * loja — cabeçalho da montra, título do separador, emails — lê daqui, e não de
 * um "12studio" escrito no código.
 *
 * Só os campos: o formulário é o da página Geral, que grava a identidade e a
 * moeda com uma só barra de guardar.
 */
export function BrandSettingsPanel({
    brand,
    data,
    errors,
    onChange,
    logo,
}: Props) {
    const year = new Date().getFullYear();

    return (
        <Panel
            title="Identidade"
            description="O nome que aparece no cabeçalho da loja, no separador do browser e nos emails aos clientes."
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="brand_name">Nome da loja</Label>
                    <Input
                        id="brand_name"
                        value={data.name}
                        maxLength={40}
                        required
                        onChange={(event) =>
                            onChange('name', event.target.value)
                        }
                    />
                    <InputError message={errors.name} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="brand_tagline">Frase do rodapé</Label>
                    <Input
                        id="brand_tagline"
                        value={data.tagline}
                        maxLength={120}
                        onChange={(event) =>
                            onChange('tagline', event.target.value)
                        }
                    />
                    <InputError message={errors.tagline} />
                </div>
            </div>

            {logo && (
                <div className="mt-4 grid gap-2">
                    <Label htmlFor="brand_logo">Logotipo</Label>
                    <ImageField
                        id="brand_logo"
                        value={logo.value}
                        preview={logo.preview}
                        onChange={logo.onChange}
                    />
                    <p className="text-sm text-muted-foreground">
                        Aparece na montra, no backoffice e nos emails. Para os
                        emails, usa PNG ou JPG.
                    </p>
                    <InputError message={logo.error} />
                </div>
            )}

            <p className="mt-4 text-sm text-muted-foreground">
                No rodapé: © {year} {data.name || brand.name}
                {data.tagline && ` — ${data.tagline}`}
            </p>
        </Panel>
    );
}
