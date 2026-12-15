import type { Tone } from '@/components/admin/status-badge';

/**
 * Particular ou empresa. Muda o label do nome no formulário e torna o NIF
 * obrigatório — não há faturação a empresa sem ele.
 */
export const CUSTOMER_TYPES = [
    { value: 'particular', label: 'Particular' },
    { value: 'empresa', label: 'Empresa' },
] as const;

/**
 * De onde vem uma pessoa da lista; uma só, por esta ordem. `account` e
 * `record` têm os dois ficha: a diferença é a conta na loja (email
 * confirmado: registo, Google ou link).
 */
export type PersonOrigin = 'account' | 'record' | 'bought' | 'newsletter';

/**
 * As origens, com o texto e o valor que vai no URL (`?origem=`). Na ordem das
 * chips; `hint` explica a origem no `title` da chip e da etiqueta.
 */
export const PERSON_ORIGINS: {
    value: PersonOrigin;
    param: string;
    label: string;
    hint: string;
    tone: Tone;
}[] = [
    {
        value: 'account',
        param: 'com-conta',
        label: 'Com conta',
        hint: 'Tem ficha e conta na loja: confirmou o email (registo, Google ou link) e pode entrar.',
        tone: 'success',
    },
    {
        value: 'record',
        param: 'so-ficha',
        label: 'Só ficha',
        hint: 'Tem ficha, mas não entra na loja: nasceu numa compra ou foi criada no backoffice.',
        tone: 'info',
    },
    {
        value: 'bought',
        param: 'comprou',
        label: 'Comprou sem conta',
        hint: 'Sem ficha: comprou como visitante.',
        tone: 'neutral',
    },
    {
        value: 'newsletter',
        param: 'newsletter',
        label: 'Só newsletter',
        hint: 'Sem ficha: só se inscreveu na newsletter.',
        tone: 'neutral',
    },
];

/** Uma pessoa da lista de Clientes (`App\Customers\PersonRow`). */
export type PersonRow = {
    /** O email normalizado, ou `#<id>` para um cliente sem email. */
    key: string;
    userId: number | null;
    email: string | null;
    name: string | null;
    origin: PersonOrigin;
    /** Inscrição na newsletter confirmada. */
    subscribed: boolean;
    /** Na base do "cliente" (`App\Customers\CustomerBase`). */
    inCustomerBase: boolean;
    /** O motivo mais forte da supressão, ou null. */
    suppression: string | null;
    /** Só para quem tem ficha. */
    customerType: string | null;
    /** Nomes das etiquetas da ficha. */
    tags: string[];
    /** Só as encomendas válidas (pagas, nem canceladas nem reembolsadas). */
    ordersCount: number;
    totalCents: number;
    lastOrderAt: string | null;
    /** "09 ago", já formatado em PT pelo servidor. */
    lastOrderAtShort: string | null;
    /** Quando a ficha nasceu ("2026-12-15 10:30", Lisboa); null sem ficha. */
    createdAt: string | null;
    /** "15 dez", ou "15 dez 2025" noutro ano; null sem ficha. */
    createdAtShort: string | null;
    /** Para onde leva a linha; nunca leva o email. */
    href: string;
};

/** A pessoa na ficha (`admin/clientes/show`): a linha da lista e mais. */
export type PersonDetail = Omit<
    PersonRow,
    'href' | 'createdAt' | 'createdAtShort'
> & {
    /** A chave das rotas por email (notas, exportar, apagar); null sem email. */
    contactKey: string | null;
    /** A língua guardada (a da inscrição, senão a da conta); null para quem existia antes das línguas. */
    locale: string | null;
    /** O dia em que a conta nasceu; null sem ficha. */
    createdAt: string | null;
    /** O canal mais frequente nas encomendas (qualquer estado); null sem encomendas. */
    usualChannel: string | null;
};

/** A ficha (`users`) por trás da pessoa, só com ficha. */
export type PersonAccount = {
    id: number;
    name: string;
    phone: string | null;
    nif: string | null;
    adminNote: string | null;
    address: {
        line1: string;
        line2: string | null;
        postalCode: string;
        city: string;
        country: string;
    } | null;
};

/**
 * Sem ficha: a conta (com outro email) onde as encomendas deste email foram
 * feitas, para o cabeçalho a ligar.
 */
export type PersonOrdersAccount = {
    id: number;
    name: string;
};

/** Uma encomenda da pessoa, de qualquer estado. */
export type PersonOrder = {
    id: number;
    orderNumber: string;
    status: string;
    paymentStatus: string;
    salesChannel: string;
    totalCents: number;
    createdAt: string | null;
    /** A campanha ou automação de onde veio a compra. */
    attribution: string | null;
};

export type CustomerDetail = {
    id: number;
    name: string;
    email: string | null;
    customerType: string;
    phone: string | null;
    nif: string | null;
    adminNote: string | null;
    line1: string | null;
    line2: string | null;
    postalCode: string | null;
    city: string | null;
    country: string;
    /** Nomes, não ids — o campo de etiquetas nunca lida com chaves. */
    tags: string[];
    createdAt: string | null;
    /** Falso assim que existe uma encomenda (regra global de eliminação). */
    canDelete: boolean;
    /** Só o dono apaga a conta a pedido do cliente (RGPD), com encomendas ou sem. */
    canErase: boolean;
};

/** Uma encomenda do cliente, no separador "Encomendas" do modal. */
export type CustomerOrderRow = {
    id: number;
    orderNumber: string;
    status: string;
    paymentStatus: string;
    salesChannel: string;
    totalCents: number;
    createdAt: string | null;
};

/**
 * O cliente que o modal está a editar, ou null quando está a criar.
 *
 * Vem por `?editar={id}` e não da linha da listagem: a linha não traz morada,
 * nota interna nem histórico, e alargá-la para os trazer era carregar vinte
 * moradas e vinte históricos em cada render da tabela para servir o único que
 * se abre. Mesmo mecanismo dos produtos.
 */
export type CustomerEditing = {
    customer: CustomerDetail;
    orders: CustomerOrderRow[];
};

export type CustomerFormData = {
    name: string;
    email: string;
    customer_type: string;
    phone: string;
    nif: string;
    admin_note: string;
    tags: string[];
    line1: string;
    line2: string;
    postal_code: string;
    city: string;
    country: string;
};

/** Campos do formulário de cliente vazios — o ponto de partida do modal. */
export const EMPTY_CUSTOMER_FORM: CustomerFormData = {
    name: '',
    email: '',
    customer_type: 'particular',
    phone: '',
    nif: '',
    admin_note: '',
    tags: [],
    line1: '',
    line2: '',
    postal_code: '',
    city: '',
    country: 'PT',
};

/**
 * O nome já chega válido pelo servidor; isto é só para o botão não estar ativo
 * a prometer uma gravação que a validação vai recusar. A regra é a mesma do
 * `StoreCustomerRequest`: nome sempre, NIF de 9 dígitos quando é empresa.
 */
export function isCustomerFormReady(data: CustomerFormData): boolean {
    return (
        data.name.trim() !== '' &&
        (data.customer_type !== 'empresa' ||
            data.nif.replace(/\D/g, '').length === 9)
    );
}

/** Cliente escolhível numa encomenda manual. */
export type CustomerOption = {
    id: number;
    name: string;
    email: string | null;
    phone: string | null;
    nif: string | null;
    address: {
        line1: string;
        line2: string | null;
        postalCode: string;
        city: string;
        country: string;
    } | null;
};
