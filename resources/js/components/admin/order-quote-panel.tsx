import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { formatCentsIn } from '@/lib/money';
import {
    cancelar,
    emitir,
} from '@/routes/admin/encomendas/rascunhos/orcamento';
import type { DraftQuote, OrderDraft } from '@/types/order';

const statuses: Record<DraftQuote['status'], string> = {
    pending: 'A aguardar aprovação',
    accepted: 'Aprovado pelo cliente',
    expired: 'Validade terminada',
    revoked: 'Cancelado',
    converted: 'Convertido em encomenda',
};

export function OrderQuotePanel({
    draft,
    dirty,
    error,
}: {
    draft: OrderDraft;
    dirty: boolean;
    error?: string;
}) {
    const { conversation, quote } = draft;
    const form = useForm({
        days: '14',
        scope: conversation?.specifications ?? '',
        promised_ship_on: '',
        attachments: [] as number[],
    });
    const [sending, setSending] = useState(false);
    const [actionError, setActionError] = useState<string | null>(null);
    const canIssue =
        !quote || quote.status === 'expired' || quote.status === 'revoked';
    const canRevoke =
        quote?.status === 'pending' || quote?.status === 'accepted';

    return (
        <Panel title="Orçamento para aprovação">
            <div className="grid gap-3 text-sm">
                {conversation && (
                    <Link
                        href={conversation.url}
                        className="w-fit underline underline-offset-4"
                    >
                        Abrir conversa {conversation.reference}
                    </Link>
                )}
                {quote && (
                    <p className="font-medium">
                        {statuses[quote.status]} ·{' '}
                        {formatCentsIn(quote.totalCents, 'EUR')}
                    </p>
                )}
                {quote?.promisedOn && (
                    <p>Expedição prevista a {quote.promisedOn}</p>
                )}
                {!!quote?.attachmentNames.length && (
                    <p>
                        Ficheiros do orçamento ·{' '}
                        {quote.attachmentNames.join(', ')}
                    </p>
                )}
                {quote?.url && (
                    <div className="flex flex-wrap gap-2">
                        <Input
                            aria-label="Link de aprovação"
                            readOnly
                            value={quote.url}
                            className="min-w-0 flex-1"
                            onFocus={(event) => event.target.select()}
                        />
                        <Button
                            type="button"
                            variant="outline"
                            onClick={async () => {
                                try {
                                    await navigator.clipboard.writeText(
                                        quote.url ?? '',
                                    );
                                    toast.success('Link copiado.');
                                } catch {
                                    toast.error(
                                        'Seleciona e copia o link manualmente.',
                                    );
                                }
                            }}
                        >
                            Copiar link
                        </Button>
                    </div>
                )}
                {canIssue && (
                    <>
                        <div className="grid max-w-36 gap-1">
                            <Label htmlFor="quote-days">Validade em dias</Label>
                            <Input
                                id="quote-days"
                                type="number"
                                min={1}
                                max={60}
                                value={form.data.days}
                                onChange={(event) =>
                                    form.setData('days', event.target.value)
                                }
                            />
                        </div>
                        <div className="grid max-w-52 gap-1">
                            <Label htmlFor="quote-promise">
                                Data prometida de expedição
                            </Label>
                            <Input
                                id="quote-promise"
                                type="date"
                                value={form.data.promised_ship_on}
                                onChange={(event) =>
                                    form.setData(
                                        'promised_ship_on',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="quote-scope">
                                Descrição para o cliente
                            </Label>
                            <Textarea
                                id="quote-scope"
                                placeholder="Medidas, personalização ou prazo acordado"
                                maxLength={2000}
                                value={form.data.scope}
                                onChange={(event) =>
                                    form.setData('scope', event.target.value)
                                }
                            />
                        </div>
                        {!!conversation?.files.length && (
                            <fieldset className="grid gap-2 rounded-md border p-3">
                                <legend className="px-1 font-medium">
                                    Ficheiros para aprovação do cliente
                                </legend>
                                {conversation.files.map((file) => (
                                    <div
                                        key={file.id}
                                        className="flex items-center gap-2"
                                    >
                                        <Checkbox
                                            id={'quote-file-' + file.id}
                                            checked={form.data.attachments.includes(
                                                file.id,
                                            )}
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'attachments',
                                                    checked
                                                        ? [
                                                              ...form.data
                                                                  .attachments,
                                                              file.id,
                                                          ]
                                                        : form.data.attachments.filter(
                                                              (id) =>
                                                                  id !==
                                                                  file.id,
                                                          ),
                                                )
                                            }
                                        />
                                        <Label
                                            htmlFor={'quote-file-' + file.id}
                                            className="min-w-0 break-all"
                                        >
                                            {file.name}
                                        </Label>
                                        <a
                                            href={file.url}
                                            download
                                            className="ml-auto shrink-0 underline underline-offset-4"
                                        >
                                            Descarregar
                                        </a>
                                    </div>
                                ))}
                            </fieldset>
                        )}
                        {dirty && (
                            <p className="text-muted-foreground">
                                Guarda as alterações do rascunho antes de
                                emitir.
                            </p>
                        )}
                        <Button
                            type="button"
                            className="w-fit rounded-full"
                            disabled={dirty || form.processing}
                            onClick={() =>
                                form.post(emitir(draft.id).url, {
                                    preserveScroll: true,
                                })
                            }
                        >
                            Emitir orçamento
                        </Button>
                    </>
                )}
                {canRevoke && (
                    <Button
                        type="button"
                        variant="outline"
                        className="w-fit rounded-full"
                        disabled={sending}
                        onClick={() => {
                            setActionError(null);
                            router.delete(cancelar(draft.id).url, {
                                preserveScroll: true,
                                onStart: () => setSending(true),
                                onError: (errors) =>
                                    setActionError(
                                        errors.quote ??
                                            'Não foi possível cancelar o orçamento.',
                                    ),
                                onFinish: () => setSending(false),
                            });
                        }}
                    >
                        Cancelar orçamento
                    </Button>
                )}
                {quote?.status === 'accepted' && (
                    <p className="text-muted-foreground">
                        Usa «Criar encomenda» para converter o orçamento
                        aprovado.
                    </p>
                )}
                <InputError
                    message={
                        error ?? actionError ?? Object.values(form.errors)[0]
                    }
                />
            </div>
        </Panel>
    );
}
