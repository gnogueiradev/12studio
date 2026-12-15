import { Link, router, usePage } from '@inertiajs/react';
import { EyeOff } from 'lucide-react';
import { useEffect } from 'react';
import { toast } from 'sonner';
import { AnnouncementBar } from '@/components/store/announcement-bar';
import { ContactFab } from '@/components/store/contact-fab';
import {
    CookieBanner,
    CookieConsentProvider,
} from '@/components/store/cookie-consent';
import { MetaPixelTracker } from '@/components/store/meta-pixel-tracker';
import { StoreFooter } from '@/components/store/store-footer';
import { StoreHeader } from '@/components/store/store-header';
import { VisitBeaconTracker } from '@/components/store/visit-beacon-tracker';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { estado as storeSettings } from '@/routes/admin/definicoes';
import type { CartData } from '@/types/shop';
import type { Storefront } from '@/types/store';

const EMPTY_STOREFRONT: Storefront = {
    menus: { header: [], footer: [] },
    contact: {},
    social: [],
    categories: [],
    logo: null,
    announcement: null,
    form: { started: '' },
    shop: false,
    cartCount: 0,
    // Sem compras não há seletor de quantidade.
    maxQty: 0,
    customer: null,
    // Sem a prop não há aviso — nem vídeos de fora.
    cookies: { decided: true, categories: [], offered: [] },
    metaPixelId: null,
    visitStats: { track: false },
};

/**
 * Layout da montra pública: header, conteúdo, rodapé e o botão "Fala
 * connosco". Os menus, os contactos e as redes vêm do servidor (prop
 * `storefront`) já no idioma da página; os textos fixos, do useT().
 *
 * A raiz leva `store-theme`: é aí que o tema da loja (ThemeSettings) muda as
 * cores e os cantos. Os painéis que abrem fora dela (menus, diálogos) levam a
 * mesma classe.
 */
export default function StoreLayout({
    children,
}: {
    children: React.ReactNode;
}) {
    const {
        storePreview,
        storefront = EMPTY_STOREFRONT,
        product,
    } = usePage().props;
    const cart = usePage().props.cart as CartData | undefined;
    const t = useT();
    const { component } = usePage();
    const { current, available, default: defaultCode } = useLocale();
    // O mesmo valor que o Blade escreve (config/locales.php, `hreflang`),
    // para o atributo não mudar de "en" para "en-IE" depois de hidratar.
    const langOf = (code: string) => {
        const option = available.find((item) => item.code === code);

        return option?.hreflang ?? option?.intl ?? 'pt-PT';
    };
    const lang = langOf(current);
    const defaultLang = langOf(defaultCode);

    // O <html lang> só é escrito pelo Blade na primeira carga. Trocar de
    // idioma é uma visita do Inertia, sem recarregar: sem isto o texto
    // passava a inglês e o leitor de ecrã continuava a lê-lo com voz
    // portuguesa (WCAG 3.1.1). Ao sair da montra para o backoffice — que é
    // sempre no idioma por omissão — o atributo volta a esse.
    useEffect(() => {
        document.documentElement.lang = lang;

        return () => {
            document.documentElement.lang = defaultLang;
        };
    }, [lang, defaultLang]);

    // Um envio (Pagar, carrinho, pedir o link) que bate na sessão expirada
    // (419) ou num limite de pedidos (429): a resposta crua do Laravel, em
    // inglês, abria num modal. Fica um aviso traduzido e o formulário como
    // estava — o 419 já renovou o token, por isso basta reenviar. As visitas
    // GET recebem a página de erro da montra (StoreErrorPage).
    useEffect(() => {
        return router.on('httpException', (event) => {
            const status = event.detail.response.status;

            if (status !== 419 && status !== 429) {
                return;
            }

            event.preventDefault();
            toast.error(t(`error.title_${status}`), {
                description: t(`error.toast_${status}`),
            });
        });
    }, [t]);

    // Na conversa, o cliente já está a falar connosco: sem o botão.
    const conversationPage = component === 'store/conversation';

    // Na página de produto, o telemóvel tem uma barra fixa em baixo com o
    // preço e o "Tenho interesse": o rodapé ganha espaço para ela, e o botão
    // "Fala connosco" sai do caminho.
    const productPage = product !== undefined;
    // O carrinho com linhas tem a sua barra fixa (total e "Finalizar
    // compra"): o botão "Fala connosco" sai também do caminho. O checkout tem
    // sempre a sua (total e "Pagar"), e o botão taparia o fim do "Pagar".
    const cartBar =
        (component === 'store/cart' && (cart?.lines.length ?? 0) > 0) ||
        component === 'store/checkout';

    return (
        <CookieConsentProvider initial={storefront.cookies}>
            <div
                className={cn(
                    'store-theme flex min-h-screen flex-col bg-background text-foreground',
                    productPage && 'pb-20 md:pb-0',
                )}
            >
                <a
                    href="#conteudo"
                    className="sr-only z-50 rounded-md bg-primary px-4 py-2 text-primary-foreground focus:not-sr-only focus:fixed focus:top-3 focus:left-3"
                >
                    {t('header.skip_to_content')}
                </a>

                <CookieBanner />
                <MetaPixelTracker pixelId={storefront.metaPixelId} />
                <VisitBeaconTracker
                    track={storefront.visitStats.track}
                    component={component}
                />

                {storePreview && (
                    <div
                        role="status"
                        className="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-foreground px-4 py-2 text-center text-sm text-background"
                    >
                        <EyeOff aria-hidden="true" className="size-4" />
                        <span>{t('preview.closed')}</span>
                        <Link
                            href={storeSettings()}
                            className="font-medium underline underline-offset-4"
                        >
                            {t('preview.open_store')}
                        </Link>
                    </div>
                )}

                {storefront.announcement && (
                    <AnnouncementBar announcement={storefront.announcement} />
                )}

                <StoreHeader
                    items={storefront.menus.header}
                    logo={storefront.logo}
                />

                <main id="conteudo" className="flex-1">
                    {children}
                </main>

                <StoreFooter storefront={storefront} />

                {!conversationPage && (
                    <ContactFab
                        contact={storefront.contact}
                        social={storefront.social}
                        className={
                            productPage || cartBar ? 'max-md:hidden' : undefined
                        }
                    />
                )}
            </div>
        </CookieConsentProvider>
    );
}
