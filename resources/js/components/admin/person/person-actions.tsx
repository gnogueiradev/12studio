import { router } from '@inertiajs/react';
import { Download, MoreHorizontal, Trash2, UserX } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { erase } from '@/routes/admin/clientes';
import {
    destroy as destroyContact,
    exportMethod,
} from '@/routes/admin/marketing/contacts';

type Props = {
    /** A chave do email; null sem email (sem dados de marketing). */
    contactKey: string | null;
    /** A ficha; null sem conta. */
    userId: number | null;
    /** Só o dono apaga (as rotas também pedem a password outra vez). */
    canErase: boolean;
};

/**
 * O menu ⋯ da ficha: os direitos do RGPD. Exportar (um ficheiro JSON, por
 * isso um link normal e não do Inertia), apagar os dados de marketing e
 * apagar a conta a pedido do cliente. Cada apagar diz o que sai e o que fica.
 */
export function PersonActions({ contactKey, userId, canErase }: Props) {
    const [confirming, setConfirming] = useState<
        'marketing' | 'account' | null
    >(null);
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | undefined>();

    const canEraseMarketing = canErase && contactKey !== null;
    const canEraseAccount = canErase && userId !== null;

    if (contactKey === null && !canEraseAccount) {
        return null;
    }

    const run = (url: string) => {
        router.delete(url, {
            onStart: () => {
                setProcessing(true);
                setError(undefined);
            },
            // Uma conta da equipa é recusada (erro em `email`).
            onError: (errors) => setError(errors.email),
            onFinish: () => {
                setProcessing(false);
                setConfirming(null);
            },
        });
    };

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        variant="outline"
                        size="icon"
                        className="rounded-full"
                        aria-label="Mais ações"
                    >
                        <MoreHorizontal />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    {contactKey !== null && (
                        <DropdownMenuItem asChild>
                            <a href={exportMethod(contactKey).url} download>
                                <Download />
                                Exportar dados
                            </a>
                        </DropdownMenuItem>
                    )}
                    {contactKey !== null &&
                        (canEraseMarketing || canEraseAccount) && (
                            <DropdownMenuSeparator />
                        )}
                    {canEraseMarketing && (
                        <DropdownMenuItem
                            variant="destructive"
                            onSelect={() => setConfirming('marketing')}
                        >
                            <Trash2 />
                            Apagar dados de marketing
                        </DropdownMenuItem>
                    )}
                    {canEraseAccount && (
                        <DropdownMenuItem
                            variant="destructive"
                            onSelect={() => setConfirming('account')}
                        >
                            <UserX />
                            Apagar a conta a pedido do cliente
                        </DropdownMenuItem>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
            <InputError message={error} />

            {canEraseMarketing && (
                <ConfirmDialog
                    open={confirming === 'marketing'}
                    onOpenChange={(open) =>
                        setConfirming(open ? 'marketing' : null)
                    }
                    title="Apagar dados de marketing"
                    description={
                        <>
                            <p>
                                Saem a inscrição na newsletter, a lista de
                                espera, as notas e o histórico de emails. Os
                                códigos pessoais por usar ficam desativados e o
                                endereço não volta a receber emails de
                                marketing.
                            </p>
                            <p className="mt-2">
                                As encomendas ficam (registo fiscal); a conta e
                                as moradas também ficam. Não se pode desfazer.
                            </p>
                        </>
                    }
                    confirmLabel="Apagar"
                    destructive
                    processing={processing}
                    onConfirm={() => run(destroyContact(contactKey).url)}
                />
            )}

            {canEraseAccount && (
                <ConfirmDialog
                    open={confirming === 'account'}
                    onOpenChange={(open) =>
                        setConfirming(open ? 'account' : null)
                    }
                    title="Apagar a conta a pedido do cliente"
                    description={
                        <>
                            <p>
                                Apaga a conta e anonimiza as encomendas. As
                                encomendas ficam, sem os dados pessoais.
                            </p>
                            <p className="mt-2">Não se pode desfazer.</p>
                        </>
                    }
                    confirmLabel="Apagar conta"
                    destructive
                    processing={processing}
                    onConfirm={() => run(erase(userId).url)}
                />
            )}
        </>
    );
}
