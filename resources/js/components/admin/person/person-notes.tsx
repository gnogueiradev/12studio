import { router, useForm } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { destroy, store } from '@/routes/admin/marketing/contacts/notes';
import type { ContactNote } from '@/types/marketing';
import { MAX_NOTE_LENGTH } from '@/types/marketing';

type Props = {
    /** A chave do email: as notas estão presas a ele. */
    contactKey: string;
    notes: ContactNote[];
};

/**
 * As notas da equipa sobre a pessoa, presas ao email. Gravar e apagar voltam
 * à ficha (o servidor redireciona para ela).
 */
export function PersonNotes({ contactKey, notes }: Props) {
    const form = useForm<{ body: string }>({ body: '' });
    const [deleting, setDeleting] = useState<ContactNote | null>(null);
    const [processing, setProcessing] = useState(false);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(store(contactKey).url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const remove = () => {
        if (deleting === null) {
            return;
        }

        router.delete(destroy({ key: contactKey, note: deleting.id }).url, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => {
                setProcessing(false);
                setDeleting(null);
            },
        });
    };

    return (
        <div className="flex flex-col gap-4">
            <form onSubmit={submit} className="flex flex-col gap-2">
                <Label htmlFor="person-note">Nova nota</Label>
                <Textarea
                    id="person-note"
                    value={form.data.body}
                    onChange={(event) =>
                        form.setData('body', event.target.value)
                    }
                    maxLength={MAX_NOTE_LENGTH}
                    rows={3}
                />
                <InputError message={form.errors.body} />
                <div className="flex items-center justify-between gap-2">
                    <span className="text-xs text-muted-foreground">
                        Só a equipa as vê.
                    </span>
                    <Button
                        type="submit"
                        disabled={
                            form.processing || form.data.body.trim() === ''
                        }
                    >
                        {form.processing && <Spinner />}
                        Adicionar nota
                    </Button>
                </div>
            </form>

            {notes.length > 0 && (
                <ul className="flex flex-col divide-y divide-border/60">
                    {notes.map((note) => (
                        <li
                            key={note.id}
                            className="flex items-start justify-between gap-3 py-3"
                        >
                            <div className="min-w-0">
                                <p className="text-sm whitespace-pre-line">
                                    {note.body}
                                </p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {note.author ?? 'Conta removida'} ·{' '}
                                    {note.createdAt ?? '—'}
                                </p>
                            </div>
                            <Button
                                variant="ghost"
                                size="icon"
                                aria-label="Apagar nota"
                                onClick={() => setDeleting(note)}
                            >
                                <Trash2 />
                            </Button>
                        </li>
                    ))}
                </ul>
            )}

            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleting(null);
                    }
                }}
                title="Apagar nota"
                description="A nota desaparece para toda a equipa. Não se pode desfazer."
                confirmLabel="Apagar"
                destructive
                processing={processing}
                onConfirm={remove}
            />
        </div>
    );
}
