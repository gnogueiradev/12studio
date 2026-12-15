import { usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { useCookieConsent } from '@/components/store/cookie-consent';
import { loadMetaPixel, metaValue, trackMeta } from '@/lib/meta-pixel';
import type { CartData, PurchaseData } from '@/types/shop';
import type { ProductDetailData } from '@/types/store';

/** As compras já contadas neste browser: recarregar a página não repete. */
const PURCHASES_KEY = '12studio_meta_purchases';

function alreadyTracked(number: string): boolean {
    try {
        const seen = JSON.parse(
            window.sessionStorage.getItem(PURCHASES_KEY) ?? '[]',
        ) as string[];

        if (seen.includes(number)) {
            return true;
        }

        window.sessionStorage.setItem(
            PURCHASES_KEY,
            JSON.stringify([...seen, number].slice(-20)),
        );
    } catch {
        // Sem sessionStorage (modo privado antigo): a Meta deduplica pelo
        // eventID na mesma.
    }

    return false;
}

/**
 * Os eventos da montra para o Pixel da Meta: PageView em cada página,
 * ViewContent no produto, InitiateCheckout no checkout e Purchase na página
 * da compra paga (o AddToCart sai do BuyBox). Nada corre sem a categoria
 * `marketing` aceite nem sem META_PIXEL_ID.
 */
export function MetaPixelTracker({ pixelId }: { pixelId: string | null }) {
    const { allows } = useCookieConsent();
    const page = usePage();
    const enabled = pixelId !== null && allows('marketing');
    const lastUrl = useRef<string | null>(null);

    useEffect(() => {
        if (!enabled || pixelId === null) {
            return;
        }

        loadMetaPixel(pixelId);
    }, [enabled, pixelId]);

    useEffect(() => {
        if (!enabled) {
            return;
        }

        // Um recarregar parcial (só uma prop) não é uma página nova.
        if (lastUrl.current === page.url) {
            return;
        }

        lastUrl.current = page.url;
        trackMeta('PageView');

        const props = page.props as {
            product?: ProductDetailData;
            cart?: CartData;
            purchase?: PurchaseData;
        };

        if (page.component === 'store/checkout' && props.cart) {
            trackMeta('InitiateCheckout', {
                currency: 'EUR',
                value: metaValue(props.cart.totalCents),
                num_items: props.cart.count,
            });
        }

        if (props.product && props.product.defaultVariantId !== null) {
            const variant = props.product.variants.find(
                (candidate) => candidate.id === props.product?.defaultVariantId,
            );

            trackMeta('ViewContent', {
                content_ids: [String(props.product.defaultVariantId)],
                content_type: 'product',
                content_name: props.product.name,
                currency: 'EUR',
                ...(variant ? { value: metaValue(variant.price) } : {}),
            });
        }
    }, [enabled, page.url, page.component, page.props]);

    // A compra: a página atualiza-se sozinha de "a confirmar" para "paga",
    // sem mudar de URL; por isso olha-se para o estado, não para o URL.
    const purchase = (page.props as { purchase?: PurchaseData }).purchase;

    useEffect(() => {
        if (
            !enabled ||
            page.component !== 'store/purchase' ||
            purchase?.state !== 'paid' ||
            !purchase.number ||
            alreadyTracked(purchase.number)
        ) {
            return;
        }

        trackMeta(
            'Purchase',
            {
                currency: 'EUR',
                value: metaValue(purchase.totalCents),
                num_items: purchase.lines.reduce(
                    (sum, line) => sum + line.qty,
                    0,
                ),
            },
            `order-${purchase.number}`,
        );
    }, [enabled, page.component, purchase]);

    return null;
}
