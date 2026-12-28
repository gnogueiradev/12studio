import { createContext, useContext, useState } from 'react';
import type { ReactNode } from 'react';

/**
 * As correções abertas e por guardar no carrinho. Cada formulário inscreve a
 * função que leva o cliente até ele; o "Finalizar compra" chama a primeira em
 * vez de seguir, para a peça não ser feita com o nome antigo.
 */
type UnsavedEdits = {
    /** Inscreve uma correção; devolve a função que a retira. */
    add: (show: () => void) => () => void;
    /** Leva o cliente à primeira, se houver. */
    showFirst: () => boolean;
};

function createUnsavedEdits(): UnsavedEdits {
    const edits = new Set<() => void>();

    return {
        add: (show) => {
            edits.add(show);

            return () => {
                edits.delete(show);
            };
        },
        showFirst: () => {
            const [first] = edits;
            first?.();

            return first !== undefined;
        },
    };
}

const UnsavedEditsContext = createContext<UnsavedEdits | null>(null);

/** À volta das linhas do carrinho e do botão que as fecha. */
export function UnsavedEditsProvider({ children }: { children: ReactNode }) {
    const [edits] = useState(createUnsavedEdits);

    return (
        <UnsavedEditsContext.Provider value={edits}>
            {children}
        </UnsavedEditsContext.Provider>
    );
}

/** Null fora do provider: aí não há nada a travar. */
export function useUnsavedEdits(): UnsavedEdits | null {
    return useContext(UnsavedEditsContext);
}
