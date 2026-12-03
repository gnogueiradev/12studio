import { usePage } from '@inertiajs/react';

import AppLogoIcon from '@/components/app-logo-icon';
import { cn } from '@/lib/utils';

function LogoSquare({ className }: { className?: string }) {
    return (
        <div
            className={cn(
                'flex aspect-square size-8 items-center justify-center rounded-md bg-sidebar-primary text-sidebar-primary-foreground',
                className,
            )}
        >
            <AppLogoIcon className="size-5 fill-current text-primary-foreground" />
        </div>
    );
}

export default function AppLogo() {
    const { name, logo } = usePage().props.brand;

    // Com logotipo, a imagem toma o lugar do quadrado e do nome. Com a barra
    // recolhida não cabe (são 32px de largura): fica o "12".
    if (logo) {
        return (
            <>
                <img
                    src={logo}
                    alt={name}
                    className="h-8 w-auto max-w-full object-contain object-left group-data-[collapsible=icon]:hidden"
                />
                <LogoSquare className="hidden group-data-[collapsible=icon]:flex" />
            </>
        );
    }

    return (
        <>
            <LogoSquare />
            <div className="ml-1 grid flex-1 text-left text-sm">
                <span className="mb-0.5 truncate leading-tight font-semibold">
                    {name}
                </span>
            </div>
        </>
    );
}
