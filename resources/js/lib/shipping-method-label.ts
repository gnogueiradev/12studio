import type { OrderDetail } from '@/types/order';

type Order = Pick<
    OrderDetail,
    'shippingMethodName' | 'deliveryMethod' | 'salesChannel'
>;

/**
 * O metodo de envio a mostrar no ecra da encomenda. A montra so grava
 * shipping_method_name na entrega em mao; no correio a escolha da cliente
 * fica em delivery_method e o nome nasce vazio. Nas encomendas manuais,
 * da Vinted, do Instagram e da Etsy um nome vazio quer dizer "por definir",
 * por isso ai nao se adivinha nada.
 */
export function shippingMethodLabel(order: Order): string | null {
    const name = order.shippingMethodName?.trim();

    if (name) {
        return name;
    }

    if (order.salesChannel === 'website' && order.deliveryMethod === 'post') {
        return 'Envio por correio';
    }

    return null;
}
