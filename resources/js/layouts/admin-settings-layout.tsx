import { Link } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { cn } from '@/lib/utils';
import { index as alerts } from '@/routes/admin/alertas';
import { index as apiKeys } from '@/routes/admin/chaves-api';
import {
    estado,
    index as general,
    producao,
    promocoes,
} from '@/routes/admin/definicoes';
import { index as etsy } from '@/routes/admin/etsy';
import { index as store } from '@/routes/admin/montra';
import { edit as appearance } from '@/routes/appearance';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';

type Group = {
    label: string;
    items: { title: string; href: string }[];
};

/**
 * Tudo o que se configura, num sítio só. O trabalho do dia a dia vive em cada
 * área (Montra, Etsy, …); as ligações e a configuração vivem aqui. A conta do
 * utilizador tem o seu próprio layout — daqui só se lá vai por um link.
 */
const GROUPS: Group[] = [
    {
        label: 'Loja',
        items: [
            { title: 'Geral', href: general().url },
            { title: 'Estado da loja', href: estado().url },
            { title: 'Montra', href: store().url },
            { title: 'Promoções', href: promocoes().url },
            { title: 'Preços e produção', href: producao().url },
        ],
    },
    {
        label: 'Integrações',
        items: [
            { title: 'Etsy', href: etsy().url },
            { title: 'Alertas', href: alerts().url },
            { title: 'Chaves de API', href: apiKeys().url },
        ],
    },
    {
        label: 'A minha conta',
        items: [
            { title: 'Perfil', href: profile().url },
            { title: 'Segurança', href: security().url },
            { title: 'Aparência', href: appearance().url },
        ],
    },
];

/**
 * As páginas de `admin/definicoes/*`, com o menu das Definições ao lado (em
 * ecrã largo) ou por cima, numa linha que faz scroll (em ecrã pequeno). Fica
 * dentro do AppLayout, como o layout da conta: ao mudar de página o menu não
 * se volta a montar.
 */
export default function AdminSettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentUrl } = useCurrentUrl();

    return (
        <div className="flex flex-1 flex-col gap-4 p-4 lg:flex-row lg:gap-8">
            <nav
                aria-label="Definições"
                className="-mx-4 flex shrink-0 gap-4 overflow-x-auto border-b border-border/60 px-4 pb-2 lg:mx-0 lg:w-48 lg:flex-col lg:gap-5 lg:self-start lg:overflow-visible lg:border-b-0 lg:px-0 lg:pb-0"
            >
                {GROUPS.map((group, index) => (
                    <div
                        key={group.label}
                        role="group"
                        aria-labelledby={`definicoes-grupo-${index}`}
                        className="flex shrink-0 items-center gap-1 border-border/60 not-first:border-l not-first:pl-4 lg:flex-col lg:items-stretch lg:not-first:border-l-0 lg:not-first:pl-0"
                    >
                        {/*
                         * O nome do grupo só em ecrã largo: na linha de cima
                         * comia o espaço dos links. Para o leitor de ecrã
                         * fica sempre (sr-only).
                         */}
                        <p
                            id={`definicoes-grupo-${index}`}
                            className="sr-only px-3 pb-1 text-xs font-medium tracking-wide text-muted-foreground uppercase lg:not-sr-only"
                        >
                            {group.label}
                        </p>
                        <ul className="flex items-center gap-1 lg:flex-col lg:items-stretch">
                            {group.items.map((item) => {
                                const active = isCurrentUrl(item.href);

                                return (
                                    <li key={item.href} className="shrink-0">
                                        <Link
                                            href={item.href}
                                            aria-current={
                                                active ? 'page' : undefined
                                            }
                                            className={cn(
                                                'block rounded-md px-3 py-1.5 text-sm whitespace-nowrap transition-colors',
                                                active
                                                    ? 'bg-muted font-medium text-foreground'
                                                    : 'text-muted-foreground hover:bg-muted/60 hover:text-foreground',
                                            )}
                                        >
                                            {item.title}
                                        </Link>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                ))}
            </nav>

            <div className="min-w-0 flex-1">{children}</div>
        </div>
    );
}
