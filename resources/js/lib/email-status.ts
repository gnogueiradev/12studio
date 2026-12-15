import type { Tone } from '@/components/admin/status-badge';

/** O tom de cada estado de um email da caixa de saída (`OutboundEmail::STATUS_*`). */
export const EMAIL_STATUS_TONES: Record<string, Tone> = {
    queued: 'neutral',
    sending: 'info',
    sent: 'success',
    failed: 'danger',
    unknown: 'warning',
    skipped: 'neutral',
};
