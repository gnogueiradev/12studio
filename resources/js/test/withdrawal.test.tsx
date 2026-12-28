import type * as inertia from '@inertiajs/react';
import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { isPersonalized } from '@/lib/personalization';
import Withdrawal from '@/pages/store/withdrawal';
import type { PersonalizationField } from '@/types/shop';

// Sem textos nas props: o ecrã mostra as chaves.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof inertia>();

    return {
        ...actual,
        usePage: () => ({
            props: { i18n: {}, storefront: { form: { started: 'carimbo' } } },
        }),
        Head: () => null,
        Link: ({ href, children }: { href: string; children: ReactNode }) => (
            <a href={href}>{children}</a>
        ),
    };
});

type Options = {
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
};

async function fillAndContinue() {
    await userEvent.type(screen.getByLabelText('form.name'), 'Ana');
    await userEvent.type(
        screen.getByLabelText('form.email'),
        'ana@example.com',
    );
    await userEvent.type(
        screen.getByLabelText('withdrawal.order_number'),
        '2026-0042',
    );
    await userEvent.click(
        screen.getByRole('button', { name: 'withdrawal.continue' }),
    );
}

describe('livre resolução', () => {
    beforeEach(() => {
        vi.restoreAllMocks();
    });

    it('só envia no segundo passo, depois de confirmar', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(((
            _url: string,
            _data: unknown,
            options: Options,
        ) =>
            options.onSuccess?.({
                props: {},
                flash: { conversation: { url: '/conversa/abc' } },
            })) as never);

        render(<Withdrawal />);
        await fillAndContinue();

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByText('2026-0042')).toBeInTheDocument();
        expect(screen.getByText('withdrawal.whole_order')).toBeInTheDocument();

        await userEvent.click(
            screen.getByRole('button', { name: 'withdrawal.confirm' }),
        );

        expect(post).toHaveBeenCalledOnce();
        expect(post.mock.calls[0][0]).toBe('/livre-resolucao');
        expect(post.mock.calls[0][1]).toMatchObject({
            order_number: '2026-0042',
            started: 'carimbo',
        });
        expect(
            await screen.findByText('withdrawal.sent_text'),
        ).toBeInTheDocument();
    });

    it('volta ao formulário quando um campo tem erro, com o que se escreveu', async () => {
        vi.spyOn(router, 'post').mockImplementation(((
            _url: string,
            _data: unknown,
            options: Options,
        ) => options.onError?.({ email: 'Email inválido' })) as never);

        render(<Withdrawal />);
        await fillAndContinue();
        await userEvent.click(
            screen.getByRole('button', { name: 'withdrawal.confirm' }),
        );

        expect(await screen.findByText('Email inválido')).toBeInTheDocument();
        expect(screen.getByLabelText('form.name')).toHaveValue('Ana');
    });
});

describe('isPersonalized', () => {
    const field = (type: PersonalizationField['type']) =>
        ({ key: type, label: type, type }) as PersonalizationField;

    it('conta o que o cliente escreve, não o que escolhe', () => {
        expect(isPersonalized([field('text')])).toBe(true);
        expect(isPersonalized([field('number')])).toBe(true);
        expect(isPersonalized([field('choice')])).toBe(false);
        expect(isPersonalized([field('note')])).toBe(false);
        expect(isPersonalized([])).toBe(false);
    });
});
