import { router } from '@inertiajs/react';

/**
 * O beacon das visitas da montra (POST /v, App\Stats\VisitRecorder). Manda
 * uma `view` por página e um `ping` de 45 em 45 segundos enquanto o separador
 * está à vista, para a contagem de "quem está online agora".
 *
 * Privacidade: o `tab` vive só na memória deste módulo (nunca em storage) e
 * o `visit` só existe com a categoria `statistics` aceite — no sessionStorage,
 * por separador. Quando o consentimento sai, a chave apaga-se e deixa de ir.
 * Quem é equipa ou está na pré-visualização nem chega a arrancar o beacon
 * (a prop `storefront.visitStats.track`), e a página de erro não conta.
 */

const VISIT_KEY = '12studio_visita';
const PING_MS = 45_000;
/** O componente das páginas de erro da montra (App\Store\StoreErrorPage). */
const ERROR_COMPONENT = 'store/error';

type Kind = 'view' | 'ping';

type Options = {
    /** O URL do POST /v. */
    url: string;
    /** Lê-se a cada envio: o consentimento pode mudar a meio da visita. */
    journeys: () => boolean;
    /** O componente da página em que o beacon arranca. */
    component: string;
};

/**
 * 32 caracteres [A-Za-z0-9], sem nunca falhar: `crypto.randomUUID` não existe
 * em http simples nem no Safari antes do 15.4.
 */
function newId(): string {
    try {
        if (typeof crypto.randomUUID === 'function') {
            return crypto.randomUUID().replace(/-/g, '');
        }

        if (typeof crypto.getRandomValues === 'function') {
            return Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) =>
                b.toString(16).padStart(2, '0'),
            ).join('');
        }
    } catch {
        // Cai para o Math.random.
    }

    let id = '';

    while (id.length < 32) {
        id += Math.random().toString(36).slice(2);
    }

    return id.slice(0, 32);
}

/** O id deste separador: só em memória, muda a cada carregamento. */
let tab: string | null = null;

/** Apaga o id da visita (o consentimento de `statistics` saiu). */
export function clearVisitId(): void {
    try {
        window.sessionStorage.removeItem(VISIT_KEY);
    } catch {
        // Sem sessionStorage não há nada para apagar.
    }
}

function visitId(journeys: boolean): string | null {
    try {
        if (!journeys) {
            window.sessionStorage.removeItem(VISIT_KEY);

            return null;
        }

        const stored = window.sessionStorage.getItem(VISIT_KEY);

        if (stored !== null && /^[A-Za-z0-9_-]{8,36}$/.test(stored)) {
            return stored;
        }

        const created = newId();
        window.sessionStorage.setItem(VISIT_KEY, created);

        return created;
    } catch {
        // Sem sessionStorage (modo privado antigo): conta-se sem percurso.
        return null;
    }
}

/** Entrada = chegou de fora do site (ou sem referrer). */
function isEntry(): boolean {
    if (document.referrer === '') {
        return true;
    }

    try {
        return new URL(document.referrer).host !== window.location.host;
    } catch {
        return true;
    }
}

function send(url: string, body: Record<string, unknown>): void {
    try {
        const json = JSON.stringify(body);

        if (
            typeof navigator.sendBeacon === 'function' &&
            navigator.sendBeacon(
                url,
                new Blob([json], { type: 'application/json' }),
            )
        ) {
            return;
        }

        void fetch(url, {
            method: 'POST',
            keepalive: true,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
            body: json,
        }).catch(() => {});
    } catch {
        // Medir nunca parte a página.
    }
}

/** Arranca o beacon; devolve a função que o desliga. */
export function startVisitBeacon(options: Options): () => void {
    try {
        return start(options);
    } catch {
        // Medir nunca parte a página: um erro aqui não chega ao React.
        return () => {};
    }
}

function start(options: Options): () => void {
    if (typeof window === 'undefined') {
        return () => {};
    }

    tab ??= newId();

    let component = options.component;
    let lastUrl: string | null = null;

    const post = (kind: Kind, entry: boolean): void => {
        try {
            postNow(kind, entry);
        } catch {
            // Medir nunca parte a página.
        }
    };

    const postNow = (kind: Kind, entry: boolean): void => {
        if (component === ERROR_COMPONENT) {
            return;
        }

        const params = new URLSearchParams(window.location.search);
        const utm = entry ? (params.get('utm_source') ?? '').slice(0, 80) : '';
        const ref = entry ? document.referrer.slice(0, 500) : '';

        send(options.url, {
            k: kind,
            path: window.location.pathname,
            entry,
            ref: ref !== '' ? ref : null,
            utm: utm !== '' ? utm : null,
            tab,
            visit: visitId(options.journeys()),
        });
    };

    post('view', isEntry());
    lastUrl = window.location.pathname + window.location.search;

    const stopNavigate = router.on('navigate', (event) => {
        component = event.detail.page.component;

        // Um recarregar parcial no mesmo endereço não é uma página nova.
        if (event.detail.page.url === lastUrl) {
            return;
        }

        lastUrl = event.detail.page.url;
        post('view', false);
    });

    const timer = window.setInterval(() => {
        if (document.visibilityState === 'visible') {
            post('ping', false);
        }
    }, PING_MS);

    return () => {
        try {
            stopNavigate();
            window.clearInterval(timer);
        } catch {
            // Nada a desfazer.
        }
    };
}
