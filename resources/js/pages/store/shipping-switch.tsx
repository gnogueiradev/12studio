import { Form, Head, usePage, usePoll } from '@inertiajs/react';
import { CircleCheck, Clock, Ban } from 'lucide-react';
import { useEffect } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useT } from '@/lib/i18n';
import { usePrice } from '@/lib/money';

type Props = {
    state:
        | 'payable'
        | 'paid'
        | 'paid_closed'
        | 'unavailable'
        | 'refund'
        | 'refunded';
    orderNumber: string;
    amountCents: number;
    returning: boolean;
};

/**
 * Os portes de uma proposta de envio por CTT (ShippingSwitchPaymentController):
 * a entrega em mão não se combinou e o cliente paga os portes para receber
 * pelos CTT. Só o número da encomenda e o valor — o link anda por emails e
 * conversas, por isso nada de morada, email nem telefone.
 */
export default function ShippingSwitchPage({
    state,
    orderNumber,
    amountCents,
    returning,
}: Props) {
    const t = useT();
    const price = usePrice();
    // O pagamento é feito no Stripe e o aviso dele pode chegar depois de o
    // cliente voltar: de 5 em 5 segundos pergunta-se só pelo estado.
    const waiting = state === 'payable' && returning;
    const { start, stop } = usePoll(
        5000,
        { only: ['state'] },
        { autoStart: false },
    );
    // O endereço desta página (com o idioma), sem o `?pago=1`.
    const action = usePage().url.split('?')[0];

    useEffect(() => {
        if (waiting) {
            start();
        } else {
            stop();
        }

        return () => {
            stop();
        };
    }, [waiting, start, stop]);

    return (
        <>
            <Head title={t('shipping_switch.title')}>
                <meta name="robots" content="noindex" />
            </Head>

            <div className="mx-auto flex w-full max-w-xl flex-col gap-6 px-4 py-12">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {t('shipping_switch.heading', { number: orderNumber })}
                </h1>

                {state === 'payable' && !returning && (
                    <>
                        <p className="text-sm text-muted-foreground">
                            {t('shipping_switch.explanation', {
                                number: orderNumber,
                                amount: price(amountCents),
                            })}
                        </p>
                        <Form method="post" action={action}>
                            {({ processing, errors }) => (
                                <>
                                    <Button
                                        type="submit"
                                        className="w-full"
                                        disabled={processing}
                                    >
                                        {processing && <Spinner />}
                                        {t('shipping_switch.button', {
                                            amount: price(amountCents),
                                        })}
                                    </Button>
                                    <InputError
                                        className="mt-2"
                                        message={errors.payment}
                                    />
                                    <p className="mt-3 text-center text-xs text-muted-foreground">
                                        {t('shipping_switch.secure')}
                                    </p>
                                </>
                            )}
                        </Form>
                    </>
                )}

                {state === 'payable' && returning && (
                    <Message icon={<Clock className="text-muted-foreground" />}>
                        {t('shipping_switch.confirming')}
                    </Message>
                )}

                {state === 'paid' && (
                    <Message icon={<CircleCheck className="text-success" />}>
                        {t('shipping_switch.paid', { number: orderNumber })}
                    </Message>
                )}

                {/* Pagos, mas a encomenda já seguiu ou fechou: sem o "vamos enviar". */}
                {state === 'paid_closed' && (
                    <Message icon={<CircleCheck className="text-success" />}>
                        {t('shipping_switch.paid_closed')}
                    </Message>
                )}

                {state === 'unavailable' && (
                    <Message icon={<Ban className="text-muted-foreground" />}>
                        {t('shipping_switch.unavailable')}
                    </Message>
                )}

                {/* Pagou uma proposta que já não estava em aberto: devolve-se. */}
                {state === 'refund' && (
                    <Message icon={<Ban className="text-muted-foreground" />}>
                        {t('shipping_switch.refund', {
                            amount: price(amountCents),
                        })}
                    </Message>
                )}

                {/* Os portes já voltaram ao cliente por inteiro. */}
                {state === 'refunded' && (
                    <Message icon={<CircleCheck className="text-success" />}>
                        {t('shipping_switch.refunded', {
                            amount: price(amountCents),
                        })}
                    </Message>
                )}
            </div>
        </>
    );
}

function Message({
    icon,
    children,
}: {
    icon: React.ReactNode;
    children: React.ReactNode;
}) {
    return (
        <p className="flex items-start gap-3 text-sm" role="status">
            <span className="mt-0.5 shrink-0 [&>svg]:size-5">{icon}</span>
            <span>{children}</span>
        </p>
    );
}
