import { Link } from '@inertiajs/react';
import { StatusBadge } from '@/components/admin/status-badge';
import { EMAIL_STATUS_TONES } from '@/lib/email-status';
import { label } from '@/lib/options';
import type { ContactEmail } from '@/types/marketing';
import {
    EMAIL_FAMILIES,
    EMAIL_KINDS,
    EMAIL_STATUSES,
    SKIP_REASONS,
    SUPPRESSION_REASONS,
} from '@/types/marketing';

type Props = {
    emails: ContactEmail[];
    /** Quantos mostra no máximo (os mais recentes). */
    emailsLimit: number;
    /** Os Emails enviados já filtrados por esta pessoa. */
    emailsHref: string | null;
};

/**
 * Os emails mais recentes da caixa de saída para esta pessoa, com os cliques
 * e o motivo de não ter saído. O resto está nos Emails enviados.
 */
export function PersonEmails({ emails, emailsLimit, emailsHref }: Props) {
    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm text-muted-foreground">
                <span>
                    Os mais recentes da caixa de saída, até {emailsLimit}.
                </span>
                {emailsHref !== null && (
                    <Link
                        href={emailsHref}
                        className="font-medium text-foreground hover:underline"
                    >
                        Ver todos nos Emails enviados
                    </Link>
                )}
            </div>

            {emails.length === 0 ? (
                <p className="rounded-xl border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                    Nenhum email para este endereço.
                </p>
            ) : (
                <div className="overflow-x-auto rounded-xl border border-border/60 bg-card px-4">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b border-border/60 text-left text-xs tracking-wider text-muted-foreground uppercase">
                                <th className="py-2 pr-3 font-medium">Data</th>
                                <th className="px-3 py-2 font-medium">Tipo</th>
                                <th className="px-3 py-2 font-medium">
                                    Estado
                                </th>
                                <th className="py-2 pl-3 font-medium">
                                    Motivo
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {emails.map((email) => (
                                <tr
                                    key={email.id}
                                    className="border-b border-border/40 align-top last:border-0"
                                >
                                    <td className="py-2 pr-3 text-muted-foreground tabular-nums">
                                        {email.sentAt ?? email.createdAt ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <span className="block">
                                            {label(EMAIL_KINDS, email.kind)}
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            {label(
                                                EMAIL_FAMILIES,
                                                email.family,
                                            )}
                                        </span>
                                        {email.clickedAt !== null && (
                                            <span className="block text-xs text-muted-foreground">
                                                clicou {email.clickedAt}
                                                {email.clicks > 1
                                                    ? ` (${email.clicks} cliques)`
                                                    : ''}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2">
                                        <StatusBadge
                                            value={email.status}
                                            label={label(
                                                EMAIL_STATUSES,
                                                email.status,
                                            )}
                                            tone={
                                                EMAIL_STATUS_TONES[
                                                    email.status
                                                ] ?? 'neutral'
                                            }
                                        />
                                    </td>
                                    <td className="py-2 pl-3 break-words text-muted-foreground">
                                        {email.skipReason !== null
                                            ? label(
                                                  SKIP_REASONS,
                                                  email.skipReason,
                                              )
                                            : email.problem !== null
                                              ? label(
                                                    SUPPRESSION_REASONS,
                                                    email.problem,
                                                )
                                              : '—'}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
