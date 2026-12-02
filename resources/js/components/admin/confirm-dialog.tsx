import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description: ReactNode;
    confirmLabel: string;
    /** Ações destrutivas usam o botão vermelho. */
    destructive?: boolean;
    processing?: boolean;
    onConfirm: () => void;
    /** Para onde vai o foco ao fechar, quando o botão que o abriu já não existe. */
    onCloseAutoFocus?: (event: Event) => void;
};

/**
 * Substitui o window.confirm() nativo. Deixa a acao explicar-se —
 * importante nas transicoes de encomenda, onde a confirmacao carrega
 * consequencias (repor stock, enviar email ao cliente).
 */
export function ConfirmDialog({
    open,
    onOpenChange,
    title,
    description,
    confirmLabel,
    destructive = false,
    processing = false,
    onConfirm,
    onCloseAutoFocus,
}: Props) {
    return (
        <Dialog
            open={open}
            // Esc e o clique fora não fecham a meio do pedido: o resultado
            // chegava com o diálogo já fechado e sem se ver se correu bem.
            onOpenChange={(next) => {
                if (next || !processing) {
                    onOpenChange(next);
                }
            }}
        >
            <DialogContent onCloseAutoFocus={onCloseAutoFocus}>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription asChild>
                        <div>{description}</div>
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={() => onOpenChange(false)}
                        disabled={processing}
                    >
                        Cancelar
                    </Button>
                    <Button
                        variant={destructive ? 'destructive' : 'default'}
                        onClick={onConfirm}
                        disabled={processing}
                    >
                        {confirmLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
