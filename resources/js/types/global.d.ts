import type { LocaleProps } from '@/lib/i18n';
import type { Auth } from '@/types/auth';
import type { Storefront } from '@/types/store';

declare module 'react' {
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            /**
             * Nome da loja e frase do rodapé, das definições; o logotipo do
             * tema (URL relativo), ou null — fica o "12".
             */
            brand: { name: string; tagline: string; logo: string | null };
            auth: Auth;
            sidebarOpen: boolean;
            /** Código ISO vindo das definições (EUR por omissão). */
            currency: string;
            /** Só nas páginas da montra: true quando está fechada e é o admin a ver. */
            storePreview?: boolean;
            /** Só nas páginas da montra (SetStoreLocale). */
            locale?: LocaleProps;
            /** Só nas páginas da montra (ShareStorefront). */
            storefront?: Storefront;
            /** Só no backoffice: conversas da montra por ler. */
            inbox?: { unread: number } | null;
            [key: string]: unknown;
        };
    }
}
