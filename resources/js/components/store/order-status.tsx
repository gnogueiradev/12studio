import { useT } from '@/lib/i18n';

/** O estado de uma encomenda, em texto: a cor sozinha não diz nada a quem não a vê. */
export function OrderStatus({
    status,
    delivery = 'post',
}: {
    status: string;
    delivery?: 'hand' | 'post';
}) {
    const t = useT();
    // Na entrega em mão só estes dois estados mudam de texto.
    const hand =
        delivery === 'hand' &&
        (status === 'ready_to_ship' || status === 'shipped');

    return (
        <span className="inline-flex rounded-full border border-border px-2.5 py-0.5 text-xs font-medium">
            {t(
                hand
                    ? `account.status_hand.${status}`
                    : `account.status.${status}`,
            )}
        </span>
    );
}
