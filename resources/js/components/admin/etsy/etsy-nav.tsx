import { Link } from '@inertiajs/react';
import { Settings } from 'lucide-react';
import { cn } from '@/lib/utils';
import { index as connection } from '@/routes/admin/etsy';
import { index as listings } from '@/routes/admin/etsy/anuncios';
import { index as shipping } from '@/routes/admin/etsy/envios';
import { index as shop } from '@/routes/admin/etsy/loja';
import { index as pricing } from '@/routes/admin/etsy/precos';

type Section = 'anuncios' | 'precos' | 'envios' | 'loja';

const SECTIONS: { key: Section; label: string; href: () => { url: string } }[] =
    [
        { key: 'anuncios', label: 'Anúncios', href: listings },
        { key: 'precos', label: 'Preços', href: pricing },
        { key: 'envios', label: 'Envios', href: shipping },
        { key: 'loja', label: 'Loja', href: shop },
    ];

/**
 * As quatro divisões da Etsy no backoffice, lado a lado. A ligação em si (chaves
 * e OAuth) fica em Definições, com a password pedida outra vez — aqui só há
 * uma porta para lá, discreta, no fim da linha.
 */
export function EtsyNav({ current }: { current: Section }) {
    return (
        <>
            <EtsyNavLinks current={current} />
            <EtsyNotice />
        </>
    );
}

/**
 * O aviso que os termos da API da Etsy mandam mostrar em quem a usa: o
 * 12studio fala com a Etsy, não é da Etsy. Em inglês, tal como ela o escreve.
 */
export function EtsyNotice() {
    return (
        <p className="mt-2 text-[11.5px] text-muted-foreground">
            The term 'Etsy' is a trademark of Etsy, Inc. This Application uses
            Etsy's API, but is not endorsed or certified by Etsy.
        </p>
    );
}

function EtsyNavLinks({ current }: { current: Section }) {
    return (
        <nav
            aria-label="Etsy"
            className="mt-4 flex flex-wrap items-center gap-x-5 gap-y-2 text-[13.5px]"
        >
            {SECTIONS.map((section) => (
                <Link
                    key={section.key}
                    href={section.href().url}
                    aria-current={section.key === current ? 'page' : undefined}
                    className={cn(
                        'border-b-2 pt-0.5 pb-1.5 transition-colors',
                        section.key === current
                            ? 'border-gold font-semibold text-foreground'
                            : 'border-transparent text-muted-foreground hover:text-foreground',
                    )}
                >
                    {section.label}
                </Link>
            ))}
            <Link
                href={connection().url}
                className="ml-auto flex items-center gap-1.5 text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
            >
                <Settings aria-hidden className="size-4" />
                Definições
            </Link>
        </nav>
    );
}
