import { usePage } from '@inertiajs/react';

import AppLogoIcon from '@/components/app-logo-icon';
import { cn } from '@/lib/utils';

type Props = {
    /** Para a imagem do logotipo: normalmente só a altura (h-9, h-10…). */
    className?: string;
    /** Para o "12" quando não há logotipo: as classes de sempre. */
    iconClassName?: string;
};

/**
 * A marca da loja: o logotipo carregado no tema, ou o "12" desenhado no código
 * quando não há nenhum. A imagem fica com a altura que lhe derem e a largura
 * que a proporção pedir — um logotipo largo não cabe num quadrado.
 */
export default function BrandMark({ className, iconClassName }: Props) {
    const { name, logo } = usePage().props.brand;

    if (!logo) {
        return <AppLogoIcon className={iconClassName} />;
    }

    return (
        <img
            src={logo}
            alt={name}
            className={cn('h-full w-auto object-contain', className)}
        />
    );
}
