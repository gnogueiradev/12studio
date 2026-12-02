import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';

export type BreadcrumbItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon | null;
    isActive?: boolean;
    /**
     * Prefixo (ou prefixos) em que o item fica ativo (as sub-páginas contam);
     * sem ele, só na própria página.
     */
    match?: string | string[];
    /** Um contador ao lado (ex.: conversas por ler). */
    badge?: number;
};

export type NavGroup = {
    label: string;
    items: NavItem[];
};
