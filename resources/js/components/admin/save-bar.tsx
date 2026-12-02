import { Link } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

/** Um erro de um campo que esta página não mostra, e onde se corrige. */
export type ErrorElsewhere = {
    key: string;
    message: string;
    page: { title: string; href: string } | null;
};

type Props = {
    /** Há alterações por guardar. */
    dirty: boolean;
    processing: boolean;
    /**
     * O texto depois de uma gravação bem-sucedida ("Guardado. …"), ou null.
     * O toast do servidor desaparece sozinho; esta linha fica.
     */
    saved: string | null;
    /** Repõe o formulário com o que está gravado. */
    onDiscard: () => void;
    /**
     * Erros que a página não mostra junto a campo nenhum: sem este resumo, a
     * gravação falhava sem se ver porquê.
     */
    elsewhere?: ErrorElsewhere[];
};

const STATUS_ID = 'save-bar-status';

/**
 * Põe o foco na linha de estado. Para quem fecha um diálogo que gravou: o
 * botão a que o foco voltaria já desapareceu com a barra.
 */
export function focusSaveStatus(): void {
    document.getElementById(STATUS_ID)?.focus();
}

/**
 * O fim de um formulário das Definições. Sem nada por guardar é só a linha de
 * estado; com alterações cola-se ao fundo do ecrã, com Descartar e Guardar,
 * para não ser preciso descer uma página comprida até ao botão.
 *
 * A linha `role="status"` está sempre lá, e não só com a barra: é ela que
 * anuncia "Guardado." a quem não vê a barra desaparecer.
 */
export function SaveBar({
    dirty,
    processing,
    saved,
    onDiscard,
    elsewhere = [],
}: Props) {
    const statusRef = useRef<HTMLParagraphElement>(null);
    const wasDirty = useRef(dirty);

    // Descartar ou guardar desmonta os botões, e o foco de quem os carregou
    // caía no <body>: o próximo Tab recomeçava do topo da página. Vai para a
    // linha de estado, que diz logo o que aconteceu. Só quando se perdeu —
    // quem gravou com Enter num campo fica nele.
    useEffect(() => {
        const active = document.activeElement;

        if (
            wasDirty.current &&
            !dirty &&
            (active === null || active === document.body)
        ) {
            statusRef.current?.focus();
        }

        wasDirty.current = dirty;
    }, [dirty]);

    const status = dirty
        ? { text: 'Alterações por guardar.', className: 'text-warning' }
        : saved
          ? { text: saved, className: 'text-success' }
          : {
                text: 'Sem alterações por guardar.',
                className: 'text-muted-foreground',
            };

    return (
        <div
            className={cn(
                'flex flex-wrap items-center gap-3',
                dirty &&
                    'sticky bottom-0 z-10 rounded-t-xl border border-b-0 border-border/60 bg-background/95 px-4 py-3 shadow-sm backdrop-blur',
            )}
        >
            {elsewhere.length > 0 && (
                <div
                    role="alert"
                    className="basis-full text-sm text-destructive"
                >
                    <p>
                        {elsewhere.length === 1
                            ? 'Há um valor inválido noutra página:'
                            : 'Há valores inválidos noutras páginas:'}
                    </p>
                    <ul className="mt-1 list-disc space-y-1 pl-5">
                        {elsewhere.map((error) => (
                            <li key={error.key}>
                                {error.message}
                                {error.page && (
                                    <>
                                        {' — '}
                                        <Link
                                            href={error.page.href}
                                            className="underline underline-offset-4"
                                        >
                                            Definições › {error.page.title}
                                        </Link>
                                    </>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            <p
                ref={statusRef}
                id={STATUS_ID}
                role="status"
                tabIndex={-1}
                className={cn('text-sm', status.className)}
            >
                {status.text}
            </p>
            {dirty && (
                <div className="ml-auto flex items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onDiscard}
                        disabled={processing}
                    >
                        Descartar
                    </Button>
                    <Button type="submit" disabled={processing}>
                        {processing && <Spinner />}
                        Guardar
                    </Button>
                </div>
            )}
        </div>
    );
}
