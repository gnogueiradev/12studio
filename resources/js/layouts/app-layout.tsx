import { usePage } from '@inertiajs/react';
import AppLayoutTemplate from '@/layouts/app/app-sidebar-layout';
import type { BreadcrumbItem } from '@/types';

export default function AppLayout({
    breadcrumbs = [],
    underSettings = false,
    children,
}: {
    breadcrumbs?: BreadcrumbItem[];
    /**
     * As páginas da conta (perfil, segurança, aparência) vivem em Definições:
     * quem tem acesso ao backoffice vê o caminho Backoffice › Definições à
     * frente. Os outros (equipa de produção) não têm para onde voltar aí.
     */
    underSettings?: boolean;
    children: React.ReactNode;
}) {
    const { auth } = usePage().props;
    const trail: BreadcrumbItem[] =
        underSettings && auth?.can?.backoffice
            ? [
                  { title: 'Backoffice', href: '/admin' },
                  { title: 'Definições', href: '/admin/definicoes' },
                  ...breadcrumbs,
              ]
            : breadcrumbs;

    return (
        <AppLayoutTemplate breadcrumbs={trail}>{children}</AppLayoutTemplate>
    );
}
