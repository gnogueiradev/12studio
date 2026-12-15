import type { ErrorElsewhere } from '@/components/admin/save-bar';
import { estado, promocoes } from '@/routes/admin/definicoes';
import { index as montra } from '@/routes/admin/montra';

/** As três páginas da montra nas Definições (a `section` do pedido). */
export type StoreSection = 'estado' | 'montra' | 'promocoes';

/**
 * As chaves do UpdateStoreSettingsRequest que cada página mostra. Gravam todas
 * pelo mesmo pedido, que completa o que a página não manda com o que está
 * gravado — e um valor gravado que já não passa na validação (um link antigo,
 * uma regra nova) chumba a gravação de uma página que nem o mostra.
 */
const SECTIONS: Record<
    StoreSection,
    { title: string; href: () => string; keys: string[] }
> = {
    estado: {
        title: 'Estado da loja',
        href: () => estado().url,
        keys: ['open', 'shop', 'hand_delivery'],
    },
    montra: {
        title: 'Montra',
        href: () => montra().url,
        keys: [
            'contact_email',
            'phone',
            'address',
            'opening_hours',
            'response_hours',
            'locales',
            'social',
        ],
    },
    promocoes: {
        title: 'Promoções',
        href: () => promocoes().url,
        keys: ['announcement', 'offers'],
    },
};

/** "social.instagram" pertence a "social"; "locales.1" a "locales". */
const owns = (keys: string[], error: string) =>
    keys.some((key) => error === key || error.startsWith(`${key}.`));

/**
 * Os erros que a página `section` não mostra, cada um com a página onde se
 * corrige. A mensagem já traz o nome legível do campo (os `attributes()` do
 * pedido), por isso não há um segundo mapa de nomes aqui.
 *
 * `errors` é o do useForm de cada página, com as chaves do seu formulário —
 * que não são as dos erros que chegam das outras partes.
 */
export function errorsElsewhere(
    errors: object,
    section: StoreSection,
): ErrorElsewhere[] {
    return Object.entries(errors).flatMap(([key, message]) => {
        if (
            typeof message !== 'string' ||
            message === '' ||
            owns(SECTIONS[section].keys, key)
        ) {
            return [];
        }

        const owner = Object.values(SECTIONS).find((page) =>
            owns(page.keys, key),
        );

        return [
            {
                key,
                message,
                page: owner ? { title: owner.title, href: owner.href() } : null,
            },
        ];
    });
}
