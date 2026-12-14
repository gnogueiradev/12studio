/**
 * O Pixel da Meta na montra (App\Marketing\MetaPixel). Só carrega depois de
 * o visitante aceitar a categoria `marketing` no aviso de cookies: até lá
 * não há script, nem cookies `_fbp`/`_fbc`, nem pedidos ao Facebook.
 *
 * Sem o snippet inline da Meta: o CSP não deixa scripts inline. A fila
 * `fbq` faz-se aqui e o script vem de connect.facebook.net (autorizado no
 * CSP só com o META_PIXEL_ID posto).
 */

type Fbq = ((...args: unknown[]) => void) & {
    callMethod?: (...args: unknown[]) => void;
    queue: unknown[][];
    push: Fbq;
    loaded: boolean;
    version: string;
};

declare global {
    interface Window {
        fbq?: Fbq;
        _fbq?: Fbq;
    }
}

const SCRIPT_SRC = 'https://connect.facebook.net/en_US/fbevents.js';

let loadedPixel: string | null = null;

/** Liga o Pixel uma vez por página carregada; chamadas seguintes não fazem nada. */
export function loadMetaPixel(pixelId: string): void {
    if (typeof window === 'undefined' || loadedPixel === pixelId) {
        return;
    }

    if (!window.fbq) {
        const fbq = function (...args: unknown[]) {
            if (fbq.callMethod) {
                fbq.callMethod(...args);
            } else {
                fbq.queue.push(args);
            }
        } as Fbq;

        fbq.queue = [];
        fbq.push = fbq;
        fbq.loaded = true;
        fbq.version = '2.0';
        window.fbq = fbq;
        window._fbq = fbq;

        const script = document.createElement('script');
        script.async = true;
        script.src = SCRIPT_SRC;
        document.head.appendChild(script);
    }

    window.fbq('init', pixelId);
    loadedPixel = pixelId;
}

/**
 * Um evento padrão. Sem o Pixel carregado (sem consentimento) não faz nada.
 * O `eventId` é o mesmo que o servidor manda na Conversions API, para a Meta
 * contar a compra uma vez.
 */
export function trackMeta(
    event:
        | 'PageView'
        | 'ViewContent'
        | 'AddToCart'
        | 'InitiateCheckout'
        | 'Purchase',
    params?: Record<string, unknown>,
    eventId?: string,
): void {
    if (loadedPixel === null || !window.fbq) {
        return;
    }

    if (eventId) {
        window.fbq('track', event, params ?? {}, { eventID: eventId });
    } else if (params) {
        window.fbq('track', event, params);
    } else {
        window.fbq('track', event);
    }
}

/** Cêntimos para o `value` da Meta (euros, com 2 casas). */
export function metaValue(cents: number): number {
    return Math.round(cents) / 100;
}
