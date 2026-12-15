import type { ReactNode } from 'react';
import { Panel } from '@/components/admin/panel';
import { StatusBadge } from '@/components/admin/status-badge';
import type { Tone } from '@/components/admin/status-badge';
import { label } from '@/lib/options';
import type { ContactSubscription } from '@/types/marketing';
import {
    EMAIL_LOCALES,
    NEWSLETTER_TOPICS,
    SUBSCRIPTION_SOURCES,
    SUBSCRIPTION_STATUSES,
    SUPPRESSION_REASONS,
} from '@/types/marketing';

const SUBSCRIPTION_TONES: Record<string, Tone> = {
    pending: 'warning',
    confirmed: 'success',
    unsubscribed: 'neutral',
};

type Props = {
    subscription: ContactSubscription | null;
    /** O motivo mais forte da supressão, ou null. */
    suppression: string | null;
    /** A língua guardada, ou null. */
    locale: string | null;
    /** Sem email não há newsletter nem supressão. */
    hasEmail: boolean;
};

/**
 * A newsletter e a prova do consentimento (de onde veio, quando se confirmou,
 * com que versão do texto), a língua guardada e a supressão, se houver.
 */
export function PersonNewsletter({
    subscription,
    suppression,
    locale,
    hasEmail,
}: Props) {
    return (
        <Panel
            title="Newsletter e consentimento"
            description="A prova do consentimento: de onde veio, quando se confirmou e com que versão do texto."
        >
            <p className="mb-3 text-sm">
                <span className="text-muted-foreground">Língua guardada: </span>
                {locale === null ? '—' : label(EMAIL_LOCALES, locale)}
            </p>

            {!hasEmail ? (
                <p className="text-sm text-muted-foreground">
                    Sem email: não recebe newsletter nem emails da loja.
                </p>
            ) : subscription === null ? (
                <p className="text-sm text-muted-foreground">
                    Nunca se inscreveu na newsletter.
                </p>
            ) : (
                <dl className="grid gap-3 text-sm sm:grid-cols-2">
                    <Row label="Estado">
                        <StatusBadge
                            value={subscription.status}
                            label={label(
                                SUBSCRIPTION_STATUSES,
                                subscription.status,
                            )}
                            tone={
                                SUBSCRIPTION_TONES[subscription.status] ??
                                'neutral'
                            }
                        />
                    </Row>
                    <Row label="Origem">
                        {label(SUBSCRIPTION_SOURCES, subscription.source)}
                    </Row>
                    <Row label="Confirmada em">
                        {subscription.confirmedAt ?? '—'}
                    </Row>
                    <Row label="Versão do consentimento">
                        {subscription.consentVersion}
                    </Row>
                    <Row label="Temas">
                        {subscription.topics.length === 0
                            ? '—'
                            : subscription.topics
                                  .map((topic) =>
                                      label(NEWSLETTER_TOPICS, topic),
                                  )
                                  .join(', ')}
                    </Row>
                    <Row label="Pedida em">{subscription.createdAt ?? '—'}</Row>
                    {subscription.unsubscribedAt !== null && (
                        <Row label="Saiu em">{subscription.unsubscribedAt}</Row>
                    )}
                </dl>
            )}

            {suppression !== null && (
                <p className="mt-4 rounded-lg bg-destructive-soft px-3 py-2 text-sm text-destructive-soft-foreground">
                    Endereço suprimido (
                    {label(SUPPRESSION_REASONS, suppression)}):{' '}
                    {suppression === 'hard_bounce'
                        ? 'não recebe email nenhum, nem os das encomendas.'
                        : 'só recebe os emails das encomendas.'}
                </p>
            )}
        </Panel>
    );
}

export function Row({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div>
            <dt className="text-muted-foreground">{label}</dt>
            <dd>{children}</dd>
        </div>
    );
}
