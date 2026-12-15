import { useEffect, useRef } from 'react';
import { useCookieConsent } from '@/components/store/cookie-consent';
import { clearVisitId, startVisitBeacon } from '@/lib/visit-beacon';
import { visit } from '@/routes/store';

/**
 * Liga o beacon das visitas (lib/visit-beacon.ts) quando o servidor diz que
 * esta página conta (`track`: contagem ligada, sem equipa nem
 * pré-visualização). O consentimento de `statistics` lê-se a cada envio, por
 * uma ref, e não fica preso ao valor do arranque.
 */
export function VisitBeaconTracker({
    track,
    component,
}: {
    track: boolean;
    component: string;
}) {
    const { allows } = useCookieConsent();
    const journeys = useRef(false);
    const first = useRef(component);

    const statistics = allows('statistics');

    // O valor atual para o beacon, e — ao retirar o consentimento — o id da
    // visita apaga-se logo, sem esperar pelo próximo envio.
    useEffect(() => {
        journeys.current = statistics;

        if (!statistics) {
            clearVisitId();
        }
    }, [statistics]);

    useEffect(() => {
        if (!track) {
            return;
        }

        return startVisitBeacon({
            url: visit.url(),
            journeys: () => journeys.current,
            component: first.current,
        });
    }, [track]);

    return null;
}
