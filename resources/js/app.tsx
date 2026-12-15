import { createInertiaApp } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AuthLayout from '@/layouts/auth-layout';
import EditorLayout from '@/layouts/editor-layout';
import StoreLayout from '@/layouts/store-layout';
import { lazyLayout } from '@/lib/lazy-layout';
import { initializeCurrency } from '@/lib/money';

// Os layouts do backoffice vêm à parte (lib/lazy-layout.tsx): sem isto, o
// app.js da montra levava a sidebar e as Definições a quem só vem comprar.
const AppLayout = lazyLayout(() => import('@/layouts/app-layout'));
const SettingsLayout = lazyLayout(() => import('@/layouts/settings/layout'));
const AdminSettingsLayout = lazyLayout(
    () => import('@/layouts/admin-settings-layout'),
);

// O que o callback do título devolve entra como HTML num `<title>`, tanto no
// SSR como no browser (o Inertia monta o head por innerHTML). O título da
// página já chega escapado; o nome da loja não — e um admin com
// `</title><plaintext>` no nome deixava todas as páginas em branco (2.ª ronda
// de segurança de 2026-12-10).
const escapeHtml = (value: string): string =>
    value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

createInertiaApp({
    // O nome da loja vem das definições (shared prop `brand`), e não de um
    // VITE_APP_NAME: esse fica gravado no build, e o mesmo build vai servir
    // mais do que uma loja.
    title: (title, page) => {
        // O `page` do callback não conhece as shared props tipadas do
        // global.d.ts; sem o nome (render isolado), fica o título da página.
        const appName = escapeHtml(
            (page.props.brand as { name?: string } | undefined)?.name ?? '',
        );

        if (!appName) {
            return title;
        }

        return title ? `${title} - ${appName}` : appName;
    },
    layout: (name) => {
        switch (true) {
            // Landing "em breve" (loja fechada) e link de pagamento: desenham
            // o ecra todo sozinhas, sem header nem footer da loja.
            case name === 'coming-soon':
            case name === 'pagar':
            case name === 'store/order-quote':
                return undefined;
            // Montra publica: todas as paginas em pages/store/. Tudo o resto
            // — admin/, settings/, dashboard — usa o AppLayout de sidebar.
            // O editor de páginas ocupa o ecrã todo, sem a sidebar.
            case name === 'admin/montra/editor':
                return EditorLayout;
            case name.startsWith('store/'):
                return StoreLayout;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            // As Definições do backoffice: o menu delas por dentro da sidebar.
            case name.startsWith('admin/definicoes/'):
                return [AppLayout, AdminSettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        // Cor da marca (--foreground / --primary claro) em vez do
        // cinzento-azulado do starter kit.
        color: '#332F2B',
    },
});

// This will set light / dark mode on load...
initializeTheme();

// Moeda das definições → formatador do lib/money, antes da primeira pintura.
initializeCurrency();
