import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';

/**
 * Pergunta antes de sair de um formulário com alterações por guardar. O mesmo
 * padrão do editor de páginas (pages/admin/montra/editor.tsx), sem a parte de
 * gravar sozinho: aqui gravar é sempre um clique de quem está a editar.
 *
 * Duas portas de saída, duas guardas: o `beforeunload` para fechar o separador
 * ou recarregar, e o `router.on('before')` para os links do backoffice, que não
 * passam pelo browser. Só as visitas GET contam — o próprio submit é um PATCH e
 * passa sem perguntar —, e nem todas: os recarregamentos parciais (`only`,
 * `except`, `reset`) não saem da página, e o prefetch dos links da barra
 * lateral dispara o mesmo evento só por se passar o rato por cima.
 *
 * O que fica de fora, de propósito: o Back e o Forward do browser. O Inertia
 * trata-os no `popstate` e repõe a página do histórico sem passar pelo
 * `before`, e um `popstate` não se cancela — a única forma de "perguntar" era
 * voltar a empurrar a entrada depois de o browser já ter saído, e isso parte o
 * histórico. Perde-se o que estava por guardar, mais nada: as páginas da
 * montra mandam só a sua parte, e as props velhas que o Back repõe já não
 * sobrescrevem o que se gravou noutra página.
 */
export function useUnsavedChanges(dirty: boolean): void {
    // Numa ref para os dois listeners se registarem uma vez só e lerem sempre
    // o valor do último render.
    const dirtyRef = useRef(dirty);

    useEffect(() => {
        dirtyRef.current = dirty;
    }, [dirty]);

    useEffect(
        () =>
            router.on('before', (event) => {
                const visit = event.detail.visit;

                if (
                    !dirtyRef.current ||
                    visit.method !== 'get' ||
                    visit.prefetch ||
                    visit.only.length > 0 ||
                    visit.except.length > 0 ||
                    visit.reset.length > 0
                ) {
                    return;
                }

                if (
                    !window.confirm(
                        'Há alterações por guardar. Sair na mesma e perdê-las?',
                    )
                ) {
                    event.preventDefault();
                }
            }),
        [],
    );

    useEffect(() => {
        const warn = (event: BeforeUnloadEvent) => {
            if (dirtyRef.current) {
                event.preventDefault();
            }
        };

        window.addEventListener('beforeunload', warn);

        return () => window.removeEventListener('beforeunload', warn);
    }, []);
}
