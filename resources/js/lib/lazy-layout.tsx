import { lazy, Suspense } from 'react';
import type { ComponentType } from 'react';

/**
 * Um layout que só se descarrega quando uma página o usa. Os do backoffice
 * (a sidebar, as Definições) iam no app.js de toda a gente: quem abria a
 * montra levava o código do backoffice inteiro, e o PageSpeed dava-o como
 * JavaScript por usar.
 *
 * No servidor (SSR) o layout carrega-se logo ao arrancar e desenha-se como um
 * componente normal: o `renderToString` não espera por um React.lazy, e
 * desenhava só o fallback. No browser é um React.lazy dentro de um Suspense,
 * e o HTML do servidor fica no ecrã até o pedaço do layout chegar e a
 * hidratação continuar. Em todo o lado há o mesmo Suspense, para o HTML do
 * servidor e o do browser baterem certo.
 *
 * O componente devolvido é sempre o mesmo: o Inertia mantém o layout entre
 * visitas (o estado da sidebar fica) porque a identidade não muda.
 */
export function lazyLayout<P extends object>(
    load: () => Promise<{ default: ComponentType<P> }>,
): ComponentType<P> {
    const Client = lazy(load);
    let Server: ComponentType<P> | null = null;

    if (import.meta.env.SSR) {
        void load().then((module) => {
            Server = module.default;
        });
    }

    return function LazyLayout(props: P) {
        // Antes de o import do servidor acabar (só nos primeiros instantes
        // depois de o SSR arrancar) fica o lazy: o browser desenha a página.
        const Layout = (import.meta.env.SSR && Server) || Client;

        return (
            <Suspense fallback={null}>
                <Layout {...props} />
            </Suspense>
        );
    };
}
