/** Formas das props da página "Visitas" (Admin\Marketing\VisitsController). */

export type VisitDay = { day: string; entries: number };

export type VisitFunnel = {
    entries: number;
    productViews: number;
    carts: number;
    emails: number;
    accounts: number;
    checkouts: number;
    orders: number;
};

export type VisitSample = {
    /** Visitas de quem aceitou "Estatísticas" no período. */
    visits: number;
    exits: { path: string; visits: number }[];
    paths: { steps: string[]; visits: number }[];
    avgSeconds: number;
};

export type VisitReportData = {
    enabled: boolean;
    journeys: boolean;
    since: string | null;
    days: VisitDay[];
    pages: { path: string; views: number }[];
    sources: { source: string; entries: number }[];
    devices: { device: string; entries: number }[];
    countries: { country: string; entries: number }[];
    funnel: VisitFunnel;
    sample: VisitSample;
};

/** O caminho que agrupa as páginas depois do teto diário. */
export const OTHER_PATH = '/outras';

const DEVICES: Record<string, string> = {
    mobile: 'Telemóvel',
    tablet: 'Tablet',
    desktop: 'Computador',
};

const SOURCES: Record<string, string> = {
    google: 'Google',
    bing: 'Bing',
    duckduckgo: 'DuckDuckGo',
    instagram: 'Instagram',
    facebook: 'Facebook',
    etsy: 'Etsy',
    pinterest: 'Pinterest',
    tiktok: 'TikTok',
    email: 'Email',
    direct: 'Direto',
    other: 'Outro site',
};

export function sourceLabel(source: string): string {
    if (source.startsWith('utm:')) {
        return `Campanha: ${source.slice(4)}`;
    }

    return SOURCES[source] ?? source;
}

export function deviceLabel(device: string): string {
    return DEVICES[device] ?? device;
}

const regionNames =
    typeof Intl !== 'undefined' && 'DisplayNames' in Intl
        ? new Intl.DisplayNames(['pt-PT'], { type: 'region' })
        : null;

/** "PT" → "Portugal"; "XX" (ou um código que o browser não conhece) → "Desconhecido". */
export function countryLabel(code: string): string {
    if (!/^[A-Z]{2}$/.test(code) || code === 'XX') {
        return 'Desconhecido';
    }

    try {
        return regionNames?.of(code) ?? code;
    } catch {
        return code;
    }
}

/** "2026-11-20" → "20 de novembro de 2026". */
export function longDate(value: string): string {
    const [year, month, day] = value.split('-').map(Number);

    return new Intl.DateTimeFormat('pt-PT', {
        dateStyle: 'long',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day)));
}

export function pathLabel(path: string): string {
    return path === OTHER_PATH ? 'Outras páginas' : path;
}
