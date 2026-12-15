import { router } from '@inertiajs/react';
import { Download, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { erase, exportMethod } from '@/routes/admin/clientes/privacy';
import { confirm } from '@/routes/password';

/** O token CSRF que o Laravel põe no cookie XSRF-TOKEN. */
function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * O pedido RGPD por email: exportar ou apagar os dados de um email, seja ou
 * não um Contacto (só um carrinho com email, a lista "em breve"). O email vai
 * no corpo do POST, nunca no URL. Só o dono o vê (as rotas também pedem a
 * password confirmada há pouco). O apagar pede confirmação, como o da ficha.
 */
export function PrivacyRequestCard() {
    const [email, setEmail] = useState('');
    const [error, setError] = useState<string | undefined>();
    const [exporting, setExporting] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const [erasing, setErasing] = useState(false);

    const ready = email.trim() !== '';

    const download = async (event: FormEvent) => {
        event.preventDefault();

        if (!ready || exporting) {
            return;
        }

        setExporting(true);
        setError(undefined);

        try {
            // Um POST que devolve um ficheiro: fora do Inertia.
            const response = await fetch(exportMethod().url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({ email: email.trim() }),
            });

            // A password deixou de estar confirmada: vai confirmar primeiro.
            if (response.status === 423 || response.redirected) {
                window.location.assign(confirm().url);

                return;
            }

            if (!response.ok) {
                const body = (await response.json().catch(() => ({}))) as {
                    errors?: { email?: string[] };
                    message?: string;
                };

                setError(
                    body.errors?.email?.[0] ??
                        body.message ??
                        'Não foi possível exportar.',
                );

                return;
            }

            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');

            link.href = url;
            link.download = `contacto-${new Date().toISOString().slice(0, 10)}.json`;
            link.click();
            URL.revokeObjectURL(url);
        } catch {
            setError('Não foi possível exportar.');
        } finally {
            setExporting(false);
        }
    };

    const wipe = () => {
        router.post(
            erase().url,
            { email: email.trim() },
            {
                preserveScroll: true,
                onStart: () => {
                    setErasing(true);
                    setError(undefined);
                },
                // Uma conta da equipa é recusada (erro em `email`).
                onError: (errors) => setError(errors.email),
                onSuccess: () => setEmail(''),
                onFinish: () => {
                    setErasing(false);
                    setConfirming(false);
                },
            },
        );
    };

    return (
        <Panel
            title="Pedido RGPD por email"
            description="Para quem pede os dados ou o apagamento e não tem ficha: um carrinho com email, a lista em breve, encomendas por pagar."
        >
            <form
                onSubmit={download}
                className="flex flex-wrap items-end gap-3"
                noValidate
            >
                <div className="grid min-w-60 flex-1 gap-1.5 sm:max-w-96">
                    <Label htmlFor="privacy-email">Email</Label>
                    <Input
                        id="privacy-email"
                        type="email"
                        value={email}
                        onChange={(event) => setEmail(event.target.value)}
                        autoComplete="off"
                        placeholder="pessoa@exemplo.pt"
                    />
                </div>
                <Button
                    type="submit"
                    variant="outline"
                    className="rounded-full"
                    disabled={!ready || exporting}
                >
                    <Download />
                    Exportar dados
                </Button>
                <Button
                    type="button"
                    variant="destructive"
                    className="rounded-full"
                    disabled={!ready}
                    onClick={() => setConfirming(true)}
                >
                    <Trash2 />
                    Apagar dados
                </Button>
            </form>
            <InputError message={error} className="mt-2" />

            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                title="Apagar os dados deste email"
                description={
                    <>
                        <p>
                            Saem o email e as provas do lembrete dos carrinhos,
                            a inscrição na newsletter, a lista de espera, as
                            notas e o histórico de emails de{' '}
                            <strong>{email.trim()}</strong>. Os códigos pessoais
                            por usar ficam desativados e o endereço não volta a
                            receber emails de marketing.
                        </p>
                        <p className="mt-2">
                            As encomendas ficam (registo fiscal); a conta e as
                            moradas também ficam. Não se pode desfazer.
                        </p>
                    </>
                }
                confirmLabel="Apagar"
                destructive
                processing={erasing}
                onConfirm={wipe}
            />
        </Panel>
    );
}
