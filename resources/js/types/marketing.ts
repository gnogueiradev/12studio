/**
 * Uma linha da lista de contactos (`App\Marketing\ContactRow`). A `key` é a
 * chave cifrada da ficha: o email nunca vai num URL.
 */
export type ContactRow = {
    key: string;
    email: string;
    /** O da conta; sem conta, o da encomenda paga mais recente. */
    name: string | null;
    /** Inscrição na newsletter confirmada. */
    subscribed: boolean;
    /** Na base do "cliente" (`App\Customers\CustomerBase`). */
    inCustomerBase: boolean;
    /** O motivo mais forte da supressão, ou null. */
    suppression: string | null;
    /** Só as pagas, nem canceladas nem reembolsadas. */
    ordersCount: number;
    /** Idem: o total das encomendas pagas. */
    totalCents: number;
    lastOrderAt: string | null;
    /** "09 ago", já formatado pelo servidor. */
    lastOrderAtShort: string | null;
};

/** `''` sem filtro; `'1'` só os que sim; `'0'` só os que não. */
export type ContactFlagFilter = '' | '1' | '0';

export type ContactFilters = {
    q: string;
    subscribed: ContactFlagFilter;
    in_customer_base: ContactFlagFilter;
    suppressed: ContactFlagFilter;
};

export type ContactDetail = ContactRow & {
    /** A língua guardada (a da inscrição, senão a da conta); null para quem existia antes das línguas. */
    locale: string | null;
    /** A conta de cliente com este email, se houver. */
    account: { id: number; name: string; createdAt: string | null } | null;
};

/** A inscrição na newsletter, com a prova do consentimento. */
export type ContactSubscription = {
    status: string;
    source: string;
    consentVersion: number;
    /** Os temas que aceitou (`NEWSLETTER_TOPICS`); uma v1 só tem o resumo mensal. */
    topics: string[];
    confirmedAt: string | null;
    unsubscribedAt: string | null;
    createdAt: string | null;
};

/** Uma encomenda do email, de qualquer estado. */
export type ContactOrder = {
    id: number;
    orderNumber: string;
    status: string;
    paymentStatus: string;
    totalCents: number;
    createdAt: string | null;
    /** A campanha ou automação de onde veio a compra. */
    attribution: string | null;
};

/** Uma linha da caixa de saída (`outbound_emails`). */
export type ContactEmail = {
    id: number;
    family: string;
    kind: string;
    status: string;
    /** Porque não saiu de propósito (`App\Email\GateDecision::REASON_*`). */
    skipReason: string | null;
    /**
     * O aviso da Brevo depois de sair: `hard_bounce` ou `complaint` (os
     * mesmos valores de `SUPPRESSION_REASONS`). Não é uma mensagem de erro.
     */
    problem: string | null;
    createdAt: string | null;
    sentAt: string | null;
    /** Cliques somados em todos os links do email. */
    clicks: number;
    /** O primeiro clique em qualquer link do email. */
    clickedAt: string | null;
};

export type ContactNote = {
    id: number;
    body: string;
    /** Null quando a conta do autor saiu. */
    author: string | null;
    createdAt: string | null;
};

export const MAX_NOTE_LENGTH = 2000;

export const SUPPRESSION_REASONS = [
    { value: 'hard_bounce', label: 'Bounce' },
    { value: 'complaint', label: 'Queixa de spam' },
    { value: 'manual', label: 'Manual' },
    { value: 'erasure', label: 'Apagamento (RGPD)' },
] as const;

/** Os `kind` da caixa de saída (o `emailKind()` de cada Mailable). */
export const EMAIL_KINDS = [
    { value: 'order_confirmation', label: 'Confirmação de encomenda' },
    { value: 'order_payment_received', label: 'Pagamento recebido' },
    { value: 'order_shipped', label: 'Encomenda enviada' },
    { value: 'newsletter', label: 'Newsletter' },
    // As campanhas dos outros tipos (`CampaignType::kind`).
    { value: 'campaign_launch', label: 'Campanha: lançamento' },
    { value: 'campaign_promo', label: 'Campanha: promoção' },
    { value: 'campaign_customers', label: 'Campanha: clientes' },
    { value: 'campaign_service', label: 'Campanha: aviso de serviço' },
    { value: 'newsletter_confirmation', label: 'Confirmação da newsletter' },
    { value: 'newsletter_invite', label: 'Convite para a newsletter' },
    {
        value: 'customer_login_link',
        label: 'Link para escolher a palavra-passe',
    },
    { value: 'customer_registration', label: 'Confirmação de conta' },
    {
        value: 'customer_password_setup',
        label: 'Escolher palavra-passe (aviso único)',
    },
    { value: 'customer_account_exists', label: 'Aviso de conta já existente' },
    { value: 'welcome_promo_code', label: 'Código de boas-vindas' },
    { value: 'repeat_offer', label: 'Oferta de nova compra' },
    { value: 'repeat_offer_reminder', label: 'Lembrete da oferta' },
    { value: 'multibanco_expiring', label: 'Referência Multibanco a expirar' },
    { value: 'abandoned_payment', label: 'Pagamento abandonado' },
    { value: 'abandoned_cart', label: 'Carrinho abandonado' },
    { value: 'browse_abandonment', label: 'Viu e não comprou' },
    { value: 'care_tips', label: 'Cuidados com a peça' },
    { value: 'review_request', label: 'Pedido de opinião' },
    { value: 'win_back', label: 'Saudades' },
    {
        value: 'first_order_anniversary',
        label: 'Aniversário da primeira compra',
    },
    { value: 'order_in_production', label: 'Encomenda em produção' },
    { value: 'order_cancelled', label: 'Encomenda cancelada' },
    { value: 'order_refunded', label: 'Encomenda reembolsada' },
    { value: 'back_in_stock', label: 'Voltou ao stock' },
    // O `emailKind()` do NewsletterWelcomeMail; as linhas das automações levam o passo.
    { value: 'newsletter_welcome', label: 'Boas-vindas da newsletter' },
    {
        value: 'newsletter_welcome_1',
        label: 'Boas-vindas da newsletter: a história',
    },
    {
        value: 'newsletter_welcome_2',
        label: 'Boas-vindas da newsletter: os mais procurados',
    },
    { value: 'conversation_opened', label: 'Conversa aberta' },
    { value: 'conversation_replied', label: 'Resposta a conversa' },
    { value: 'api_key_created', label: 'Chave API criada' },
    { value: 'staff_account_changed', label: 'Conta da equipa alterada' },
    { value: 'staff_email_changed', label: 'Email da conta da equipa mudado' },
    { value: 'unknown', label: 'Desconhecido' },
] as const;

export const SUBSCRIPTION_STATUSES = [
    { value: 'pending', label: 'Por confirmar' },
    { value: 'confirmed', label: 'Confirmada' },
    { value: 'unsubscribed', label: 'Saiu' },
] as const;

/** As línguas dos emails (config/locales.php), com o nome em português. */
export const EMAIL_LOCALES = [
    { value: 'pt', label: 'Português' },
    { value: 'es', label: 'Espanhol' },
    { value: 'en', label: 'Inglês' },
    { value: 'fr', label: 'Francês' },
] as const;

export const SUBSCRIPTION_SOURCES = [
    { value: 'login_link', label: 'Link de entrada' },
    { value: 'google', label: 'Google' },
    { value: 'registration', label: 'Criação de conta' },
    { value: 'purchase', label: 'Compra' },
    { value: 'account', label: 'Conta' },
    { value: 'waitlist', label: 'Lista de espera' },
    { value: 'footer', label: 'Rodapé' },
    { value: 'preferences', label: 'Centro de preferências' },
] as const;

/** Os temas da newsletter (`App\Newsletter\NewsletterTopics`), pela ordem de lá. */
export const NEWSLETTER_TOPICS = [
    { value: 'monthly', label: 'Resumo mensal' },
    { value: 'news', label: 'Novidades' },
    { value: 'promos', label: 'Promoções' },
    { value: 'reminders', label: 'Lembretes de compras' },
] as const;

export const EMAIL_FAMILIES = [
    { value: 'transactional', label: 'Encomenda' },
    { value: 'request', label: 'Pedido' },
    { value: 'customer', label: 'Cliente' },
    { value: 'marketing', label: 'Marketing' },
    { value: 'internal', label: 'Interno' },
] as const;

export const EMAIL_STATUSES = [
    { value: 'queued', label: 'Na fila' },
    { value: 'sending', label: 'A enviar' },
    { value: 'sent', label: 'Enviado' },
    { value: 'failed', label: 'Falhou' },
    { value: 'unknown', label: 'Desconhecido' },
    { value: 'skipped', label: 'Não saiu' },
] as const;

export const SKIP_REASONS = [
    { value: 'suppressed', label: 'Endereço suprimido' },
    { value: 'no_consent', label: 'Sem consentimento' },
    { value: 'no_topic', label: 'Tema não escolhido' },
    { value: 'no_customer_base', label: 'Fora da base de clientes' },
    { value: 'quiet_hours', label: 'Horas de silêncio' },
    { value: 'daily_cap', label: 'Limite diário' },
    { value: 'automation_first', label: 'Uma automação primeiro' },
    { value: 'automation_off', label: 'Automação desligada' },
    { value: 'no_longer_applies', label: 'Já não se aplicava' },
    { value: 'no_base', label: 'Sem base legal' },
    { value: 'campaign_stopped', label: 'Envio parado' },
] as const;

/** Os números das corridas de uma automação (`Automations::stats`). */
export type AutomationStats = {
    /** Os emails agendados (com linha na caixa de saída). */
    scheduled: number;
    sent: number;
    /** Na fila ou a sair. */
    waiting: number;
    /** Os que não saíram, por motivo (`SKIP_REASONS`). */
    skipped: Record<string, number>;
};

/**
 * Os números de uma campanha ou de uma automação (`App\Marketing\MarketingStats`):
 * as pessoas que clicaram, os cliques, as compras atribuídas e a receita delas.
 */
export type MarketingStats = {
    clickers: number;
    clicks: number;
    orders: number;
    revenue_cents: number;
};

/** Uma automação no backoffice (`AutomationController::index`). */
export type AutomationRow = {
    key: string;
    label: string;
    description: string;
    /**
     * As famílias com que os emails podem sair (`EMAIL_FAMILIES`). O carrinho
     * e o pagamento abandonados têm duas: cliente ou, a quem ainda não é
     * cliente, marketing. Vazia sem templates no catálogo.
     */
    families: string[];
    /** Com interruptor próprio (as ofertas, nas definições da montra). */
    external: boolean;
    enabled: boolean;
    /** Desde quando está ligada; null desligada ou com interruptor próprio. */
    enabledAt: string | null;
    /** Quem a ligou ou desligou por último. */
    changedBy: string | null;
    templates: { key: string; label: string }[];
    /** Só o pedido de opinião tem definições. */
    settings: { url: string | null } | null;
    /**
     * Quantos emails saem se se ligar agora; null se a contagem falhou (e
     * então não se pode ligar).
     */
    dueCount: number | null;
    stats: AutomationStats;
    /** Cliques e compras atribuídas, na mesma janela dos `stats`. */
    results: MarketingStats;
};

/** Os números de um mês de calendário em Lisboa (`MarketingStats::month`). */
export type MarketingMonth = {
    /** `AAAA-MM`. */
    label: string;
    /** Emails enviados no mês, por família (`EMAIL_FAMILIES`). */
    sent_by_family: Record<string, number>;
    clickers: number;
    orders: number;
    revenue_cents: number;
    new_subscriptions: number;
    unsubscribes: number;
};

/** Uma automação ligada, no painel de Marketing. */
export type MarketingDashboardAutomation = {
    key: string;
    label: string;
    stats: AutomationStats;
    results: MarketingStats;
};

/** Uma linha do cartão "Próximas datas" (`App\Marketing\SeasonalCalendar`). */
export type CalendarDate = {
    /** `new_year`… no catálogo; `own:12` numa data do dono. */
    key: string;
    source: 'catalogue' | 'own';
    id: number | null;
    name: string;
    /** "2026-12-25". */
    date: string;
    days_until: number;
    lead_days: number;
    /** Até quando convém preparar a campanha, "2026-11-25". */
    prepare_by: string;
    prepare_expired: boolean;
    /** O assunto sugerido para a campanha. */
    subject: string;
};

export type CalendarCatalogueDate = {
    key: string;
    name: string;
    hidden: boolean;
};

export type CalendarOwnDate = {
    id: number;
    name: string;
    month: number;
    day: number;
    lead_days: number;
    subject: string | null;
};

export type MarketingCalendar = {
    /** O hoje de Lisboa, "2026-12-15". */
    today: string;
    upcoming: CalendarDate[];
    catalogue: CalendarCatalogueDate[];
    own: CalendarOwnDate[];
    limits: { lead_days: number };
};

/** Uma linha da página dos emails enviados (`SentEmailController::index`). */
export type SentEmailRow = {
    id: number;
    email: string;
    /** A chave da ficha; null para quem não é contacto. */
    contactKey: string | null;
    name: string | null;
    family: string;
    kind: string;
    /** O assunto da newsletter ou a automação (com o passo); null num email directo. */
    sourceLabel: string | null;
    status: string;
    skipReason: string | null;
    /** O aviso da Brevo (`SUPPRESSION_REASONS`). */
    problem: string | null;
    /** "2026-12-15 10:00", hora de Lisboa. */
    nextAttemptAt: string | null;
    sentAt: string | null;
    createdAt: string | null;
    /** Cliques somados; null com a medição desligada. */
    clicks: number | null;
};

/** A query string da página, com `''` onde não há filtro. */
export type SentEmailFilters = {
    q: string;
    familia: string;
    estado: string;
    tipo: string;
    origem: string;
    /** `AAAA-MM-DD`, em Lisboa. */
    de: string;
    ate: string;
    /** A `ContactKey` da pessoa. */
    pessoa: string;
};

export type SentEmailSources = {
    automations: { value: string; label: string }[];
    newsletters: { value: string; label: string }[];
};

/** O detalhe de um email, carregado com `?ver={id}`. */
export type SentEmailDetail = {
    id: number;
    attempts: number;
    providerMessageId: string | null;
    templateVersion: number | null;
    locale: string | null;
    variant: string | null;
    links: { url: string; clicks: number; firstClickedAt: string | null }[];
    /** A pré-visualização do template do tipo, se houver um. */
    templatePreviewUrl: string | null;
};
