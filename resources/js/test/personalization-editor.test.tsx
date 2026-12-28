import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it } from 'vitest';
import { PersonalizationEditor } from '@/components/admin/personalization-editor';
import type { PersonalizationFieldInput } from '@/types/catalog';

const field = (sizes: string[]): PersonalizationFieldInput => ({
    key: 'cor',
    label: 'Cor',
    type: 'text',
    required: false,
    maxLength: null,
    options: [],
    sizes,
});

function Editor({
    sizes,
    archived = [],
    saved,
}: {
    sizes: string[];
    archived?: string[];
    saved: string[];
}) {
    const [fields, setFields] = useState([field(saved)]);

    return (
        <>
            <PersonalizationEditor
                fields={fields}
                surcharge=""
                sizes={[
                    ...sizes.map((label) => ({ label, onSale: true })),
                    ...archived.map((label) => ({ label, onSale: false })),
                ]}
                onChange={setFields}
                errors={{}}
            />
            <output>{JSON.stringify(fields[0].sizes)}</output>
        </>
    );
}

const saved = () =>
    JSON.parse(document.querySelector('output')?.textContent ?? 'null');

describe('"Só nestes tamanhos" no editor', () => {
    it('liga e desliga o campo de um tamanho', async () => {
        render(<Editor sizes={['1 rena', 'Conjunto de 3']} saved={[]} />);
        const set = screen.getByRole('checkbox', { name: 'Conjunto de 3' });

        await userEvent.click(set);
        expect(saved()).toEqual(['Conjunto de 3']);
        expect(
            screen.getByRole('checkbox', { name: '1 rena' }),
        ).not.toBeChecked();

        await userEvent.click(set);
        expect(saved()).toEqual([]);
    });

    it('não aparece quando não há por onde escolher', () => {
        render(<Editor sizes={['Único']} saved={[]} />);

        expect(screen.queryByText('Só nestes tamanhos')).toBeNull();
    });

    it('avisa que o tamanho escolhido só tem variantes arquivadas', () => {
        render(
            <Editor
                sizes={['1 rena', 'Trio']}
                archived={['Conjunto de 3']}
                saved={['Conjunto de 3']}
            />,
        );

        expect(
            screen.getByRole('checkbox', { name: /Conjunto de 3.*arquivado/ }),
        ).toBeChecked();
    });

    it('deixa desligar um tamanho que já não existe', async () => {
        render(<Editor sizes={['1 rena']} saved={['Conjunto de 3']} />);

        await userEvent.click(
            screen.getByRole('checkbox', { name: /já não existe/ }),
        );
        expect(saved()).toEqual([]);
    });
});
