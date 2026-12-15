/** Formas das props do painel do backoffice (Admin\DashboardController). */

/** O bloco "Para tratar hoje". O stock baixo vem de `DashboardKpis`. */
export type DashboardTodo = {
    /** Encomendas pagas que ainda não começaram a ser produzidas. */
    toStart: number;
    toShip: number;
    /** Entregas em mão pagas ainda por combinar com o cliente. */
    handToArrange: number;
    /** Entregas em mão paradas à espera do cliente (proposta de CTT em aberto). */
    handWaiting: number;
    /** O mesmo número do contador de Conversas na barra lateral. */
    unreadConversations: number;
};

export type DashboardKpis = {
    /** Ano civil corrente, para o rótulo do cartão. */
    year: number;
    /** Receita paga desde 1 de janeiro. */
    revenueYearCents: number;
    paidOrdersYear: number;
    /** Mês corrente por extenso ("novembro"), para o rótulo do cartão. */
    month: string;
    /** Receita paga desde o dia 1 do mês corrente. */
    revenueMonthCents: number;
    paidOrdersMonth: number;
    revenue30Cents: number;
    /** null quando não há período anterior com que comparar. */
    revenueDeltaPercent: number | null;
    ordersThisWeek: number;
    awaitingPayment: number;
    paidOrders30: number;
    avgOrderCents: number;
    lowStockCount: number;
    /** Os dois primeiros produtos em falta, para a linha de contexto. */
    lowStockNames: string[];
};

/** Fichas de cliente novas (dias e mês de Lisboa) e o total. */
export type DashboardCustomers = {
    today: number;
    month: number;
    total: number;
};

export type StatusCount = {
    status: string;
    count: number;
};

export type WeekBucket = {
    /** "4 ago" — o início da semana. */
    weekLabel: string;
    /** Mês abreviado, para o eixo horizontal. */
    month: string;
    cents: number;
    /** Semana do mês corrente: sai destacada a dourado. */
    current: boolean;
};

export type RecentOrder = {
    id: number;
    orderNumber: string;
    customerName: string;
    status: string;
    totalCents: number;
    /** "Vaso ondulado · 2 un. +1" — já montado no servidor. */
    summary: string;
};

export type PrintingItem = {
    id: number;
    orderId: number;
    orderNumber: string;
    customerName: string;
    productName: string;
    variantLabel: string | null;
    qty: number;
};

export type ProductionSnapshot = {
    printing: PrintingItem[];
    /** Itens à espera de entrar na impressora. */
    queued: number;
};

export type DashboardAlert = {
    label: string;
    href: string;
};

/** Os dois cartões das visitas (App\Stats\VisitReport::now). */
export type DashboardVisits = {
    /** Contagem ligada? Desligada, os cartões dizem-no. */
    enabled: boolean;
    /** O dia mais antigo com contadores (`AAAA-MM-DD`), se houver histórico. */
    since: string | null;
    online: { total: number; product: number };
    entriesToday: number;
    /** Entradas de ontem até à hora de agora. */
    entriesYesterdaySameHour: number;
};
