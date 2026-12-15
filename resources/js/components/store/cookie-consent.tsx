import { Link } from '@inertiajs/react';
import { ChevronDown, Cookie } from 'lucide-react';
import {
    createContext,
    useCallback,
    useContext,
    useMemo,
    useState,
} from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useLocalizedUrl, useT } from '@/lib/i18n';
import { postJson } from '@/lib/post-json';
import { cookies as saveCookiesRoute } from '@/routes/store';
import type { CookieCategory, CookieConsentState } from '@/types/store';

type Action = 'accept_all' | 'reject_all' | 'custom' | 'video';

type CookieConsentContext = {
    state: CookieConsentState;
    /** Se o visitante aceitou esta categoria. */
    allows: (category: CookieCategory) => boolean;
    /** Grava a escolha no servidor; false se o pedido falhou (já avisou). */
    save: (categories: CookieCategory[], action: Action) => Promise<boolean>;
    openSettings: () => void;
};

/**
 * Fora da montra (o backoffice) ninguém pede licença a ninguém: é a
 * ferramenta da equipa, e os vídeos carregam. A montra tem sempre o
 * CookieConsentProvider do StoreLayout por cima.
 */
const OUTSIDE_STORE: CookieConsentContext = {
    state: { decided: true, categories: [], offered: [] },
    allows: () => true,
    save: async () => true,
    openSettings: () => {},
};

const Context = createContext<CookieConsentContext>(OUTSIDE_STORE);

export function useCookieConsent(): CookieConsentContext {
    return useContext(Context);
}

/** A página da política (com a lista dos cookies). */
const POLICY_PATH = '/privacidade';

type CookieRow = {
    /** O nome do cookie; sem nome, é um registo que não vive no browser. */
    name?: string;
    purpose: string;
    lasts: string;
};

/**
 * Os cookies de cada categoria, como na política de privacidade
 * (docs/paginas-legais-rascunho.md, "Cookies"). Os nomes são os que o
 * browser mostra; os textos vêm do store.php de cada idioma (`cookies.*`).
 */
const COOKIES: Record<'necessary' | CookieCategory, CookieRow[]> = {
    necessary: [
        { name: '12studio-session', purpose: 'session', lasts: '2h' },
        { name: 'XSRF-TOKEN', purpose: 'xsrf', lasts: '2h' },
        { name: '12studio_carrinho', purpose: 'cart', lasts: '60d' },
        { name: 'remember_customer_…', purpose: 'remember', lasts: '60d' },
        { name: 'login_link', purpose: 'login_link', lasts: '30m' },
        { name: 'appearance', purpose: 'appearance', lasts: '1y' },
        { name: '12studio_cookies', purpose: 'consent', lasts: '6m' },
    ],
    media: [
        { name: 'YouTube', purpose: 'youtube', lasts: 'third' },
        { name: 'Vimeo', purpose: 'vimeo', lasts: 'third' },
    ],
    personalization: [{ purpose: 'views', lasts: '90d' }],
    statistics: [{ name: '12studio_visita', purpose: 'visit', lasts: 'tab' }],
    marketing: [
        { name: '_fbp', purpose: 'fbp', lasts: '90d' },
        { name: '_fbc', purpose: 'fbc', lasts: '90d' },
        { name: 'Meta', purpose: 'meta', lasts: 'third' },
    ],
};

/**
 * O consentimento de cookies da montra (App\Store\CookieConsent): o estado
 * vem do servidor (prop `storefront.cookies`) e muda aqui quando o
 * visitante escolhe. O StoreLayout é persistente, por isso a escolha vale
 * logo nas páginas seguintes sem esperar pela prop.
 */
export function CookieConsentProvider({
    initial,
    children,
}: {
    initial: CookieConsentState;
    children: React.ReactNode;
}) {
    const t = useT();
    const [state, setState] = useState(initial);
    const [settingsOpen, setSettingsOpen] = useState(false);

    const save = useCallback(
        async (categories: CookieCategory[], action: Action) => {
            try {
                const next = await postJson<CookieConsentState>(
                    saveCookiesRoute.url(),
                    { categories, action },
                );

                setState(next);
                setSettingsOpen(false);

                return true;
            } catch {
                toast.error(t('cookies.error'));

                return false;
            }
        },
        [t],
    );

    const value = useMemo<CookieConsentContext>(
        () => ({
            state,
            allows: (category) => state.categories.includes(category),
            save,
            openSettings: () => setSettingsOpen(true),
        }),
        [state, save],
    );

    return (
        <Context.Provider value={value}>
            {children}
            <CookieSettingsDialog
                open={settingsOpen}
                onOpenChange={setSettingsOpen}
            />
        </Context.Provider>
    );
}

/**
 * O aviso da primeira visita. Não bloqueia a página (nada de "cookie
 * wall"): fica no canto até o visitante escolher. "Rejeitar" e "Aceitar"
 * têm o mesmo peso — recusar tem de ser tão fácil como aceitar.
 *
 * No DOM fica logo depois do "Saltar para o conteúdo", para quem navega
 * com o teclado chegar a ele antes do resto da página.
 */
export function CookieBanner() {
    const t = useT();
    const url = useLocalizedUrl();
    const { state, save, openSettings } = useCookieConsent();
    const [busy, setBusy] = useState(false);

    if (state.decided) {
        return null;
    }

    const choose = async (categories: CookieCategory[], action: Action) => {
        setBusy(true);
        await save(categories, action);
        setBusy(false);
    };

    return (
        <section
            aria-labelledby="cookie-banner-title"
            className="fixed inset-x-0 bottom-0 z-50 p-3 sm:p-4 md:right-auto md:bottom-6 md:left-6 md:max-w-md md:p-0"
        >
            <div className="rounded-lg border border-border bg-background p-5 text-foreground shadow-lg">
                <h2
                    id="cookie-banner-title"
                    className="flex items-center gap-2 text-base font-semibold"
                >
                    <Cookie aria-hidden="true" className="size-5" />
                    {t('cookies.banner_title')}
                </h2>
                <p className="mt-2 text-sm text-muted-foreground">
                    {t('cookies.banner_text')}{' '}
                    <Link
                        href={url(POLICY_PATH)}
                        className="font-medium text-foreground underline underline-offset-4"
                    >
                        {t('cookies.policy')}
                    </Link>
                </p>
                <div className="mt-4 grid grid-cols-2 gap-2">
                    <Button
                        variant="outline"
                        disabled={busy}
                        onClick={() => choose([], 'reject_all')}
                    >
                        {t('cookies.reject_all')}
                    </Button>
                    <Button
                        variant="outline"
                        disabled={busy}
                        onClick={() => choose(state.offered, 'accept_all')}
                    >
                        {t('cookies.accept_all')}
                    </Button>
                    <Button
                        variant="ghost"
                        className="col-span-2 underline-offset-4 hover:underline"
                        disabled={busy}
                        onClick={openSettings}
                    >
                        {t('cookies.customize')}
                    </Button>
                </div>
            </div>
        </section>
    );
}

/** "Definições de cookies": o aviso em "Personalizar" e o link do rodapé. */
function CookieSettingsDialog({
    open,
    onOpenChange,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const t = useT();

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="store-theme max-h-[90vh] overflow-y-auto bg-background text-foreground sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle className="text-xl">
                        {t('cookies.settings')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('cookies.dialog_intro')}
                    </DialogDescription>
                </DialogHeader>
                {/* Montado a cada abertura: as caixas partem sempre do que está guardado. */}
                {open && <CookieSettingsForm />}
            </DialogContent>
        </Dialog>
    );
}

function CookieSettingsForm() {
    const t = useT();
    const url = useLocalizedUrl();
    const { state, save } = useCookieConsent();
    // Sem escolha feita, as caixas começam desmarcadas: o consentimento
    // tem de ser um gesto, nunca uma caixa já marcada.
    const [chosen, setChosen] = useState<CookieCategory[]>(state.categories);
    const [busy, setBusy] = useState(false);

    const choose = async (categories: CookieCategory[], action: Action) => {
        setBusy(true);

        if (await save(categories, action)) {
            toast.success(t('cookies.saved'));
        }

        setBusy(false);
    };

    const toggle = (category: CookieCategory, on: boolean) =>
        setChosen((current) =>
            on
                ? [...current.filter((item) => item !== category), category]
                : current.filter((item) => item !== category),
        );

    return (
        <>
            <ul className="flex flex-col gap-3">
                <CategoryRow category="necessary" checked disabled />
                {state.offered.map((category) => (
                    <CategoryRow
                        key={category}
                        category={category}
                        checked={chosen.includes(category)}
                        onCheckedChange={(on) => toggle(category, on)}
                    />
                ))}
            </ul>

            <p className="text-sm text-muted-foreground">
                <Link
                    href={url(POLICY_PATH)}
                    className="underline underline-offset-4 hover:text-foreground"
                >
                    {t('cookies.policy')}
                </Link>
            </p>

            <DialogFooter className="gap-2 sm:justify-between">
                <Button
                    variant="outline"
                    disabled={busy}
                    onClick={() => choose([], 'reject_all')}
                >
                    {t('cookies.reject_all')}
                </Button>
                <div className="flex flex-col-reverse gap-2 sm:flex-row">
                    <Button
                        variant="outline"
                        disabled={busy}
                        onClick={() => choose(chosen, 'custom')}
                    >
                        {t('cookies.save')}
                    </Button>
                    <Button
                        variant="outline"
                        disabled={busy}
                        onClick={() => choose(state.offered, 'accept_all')}
                    >
                        {t('cookies.accept_all')}
                    </Button>
                </div>
            </DialogFooter>
        </>
    );
}

function CategoryRow({
    category,
    checked,
    disabled = false,
    onCheckedChange,
}: {
    category: 'necessary' | CookieCategory;
    checked: boolean;
    disabled?: boolean;
    onCheckedChange?: (checked: boolean) => void;
}) {
    const t = useT();
    const id = `cookie-category-${category}`;

    return (
        <li className="rounded-lg border border-border p-4">
            <div className="flex items-start gap-3">
                <Checkbox
                    id={id}
                    checked={checked}
                    disabled={disabled}
                    onCheckedChange={(value) =>
                        onCheckedChange?.(value === true)
                    }
                    aria-describedby={`${id}-text`}
                    className="mt-0.5"
                />
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <Label htmlFor={id} className="font-semibold">
                            {t(`cookies.category.${category}.title`)}
                        </Label>
                        {disabled && (
                            <span className="text-xs text-muted-foreground">
                                {t('cookies.always_on')}
                            </span>
                        )}
                    </div>
                    <p
                        id={`${id}-text`}
                        className="text-sm text-muted-foreground"
                    >
                        {t(`cookies.category.${category}.text`)}
                    </p>

                    <details className="group mt-1 text-sm">
                        <summary className="flex cursor-pointer list-none items-center gap-1 font-medium [&::-webkit-details-marker]:hidden">
                            {t('cookies.details')}
                            <ChevronDown
                                aria-hidden="true"
                                className="size-4 transition-transform group-open:rotate-180"
                            />
                        </summary>
                        <ul className="mt-2 flex flex-col gap-2">
                            {COOKIES[category].map((row) => (
                                <li
                                    key={row.purpose}
                                    className="rounded-md bg-muted/60 px-3 py-2"
                                >
                                    {row.name && (
                                        <code className="font-mono text-xs break-all">
                                            {row.name}
                                        </code>
                                    )}
                                    <p className="text-muted-foreground">
                                        {t(`cookies.cookie.${row.purpose}`)}
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        {t('cookies.duration')}:{' '}
                                        {t(`cookies.lasts.${row.lasts}`)}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    </details>
                </div>
            </div>
        </li>
    );
}

/** O link do rodapé que reabre as escolhas: retirar o consentimento tem de ser tão fácil como dá-lo. */
export function CookieSettingsButton({ className }: { className?: string }) {
    const t = useT();
    const { openSettings } = useCookieConsent();

    return (
        <button type="button" onClick={openSettings} className={className}>
            {t('cookies.settings')}
        </button>
    );
}
