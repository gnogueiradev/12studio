import { router } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { erase } from '@/routes/admin/clientes';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    customerId: number;
    name: string;
};

/**
 * Apagar a conta a pedido do cliente (RGPD), com o que sai e o que fica, como
 * o `App\Customers\AccountErasure` faz. Um só texto para o modal de editar e
 * para o menu da ficha. Só o dono o vê (a rota também pede a password).
 */
export function AccountEraseDialog({
    open,
    onOpenChange,
    customerId,
    name,
}: Props) {
    const [erasing, setErasing] = useState(false);

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            title="Apagar a conta a pedido do cliente"
            description={
                <>
                    <p>
                        A conta de <strong>{name}</strong> é apagada com as
                        moradas, o carrinho, as visitas, os dados de marketing
                        (newsletter, notas, histórico de emails), as conversas
                        sem encomenda (com os anexos) e os rascunhos de
                        encomenda com este email. O endereço não volta a receber
                        emails de marketing.
                    </p>
                    <p className="mt-2">
                        As encomendas ficam, sem ligação à conta: são registo
                        fiscal e perdem os dados pessoais aos 10 anos. As
                        conversas que deram encomenda ficam até ao prazo delas.
                        Não se pode desfazer.
                    </p>
                </>
            }
            confirmLabel="Apagar conta"
            destructive
            processing={erasing}
            onConfirm={() => {
                router.delete(erase(customerId).url, {
                    onStart: () => setErasing(true),
                    onFinish: () => {
                        setErasing(false);
                        onOpenChange(false);
                    },
                });
            }}
        />
    );
}
