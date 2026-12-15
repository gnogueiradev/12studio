import { Link, router } from '@inertiajs/react';
import { ChevronDown, LogOut, Package, User, UserPen } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useLocalizedUrl, useT } from '@/lib/i18n';

/**
 * A conta no cabeçalho, ao lado do carrinho. Sem sessão é um link para
 * /entrar. Com sessão mostra a inicial e o primeiro nome — é assim que se vê
 * que se está dentro — e abre um menu com as encomendas, os dados e o "Sair".
 */
export function AccountButton({
    customer,
}: {
    customer: { name: string } | null;
}) {
    const t = useT();
    const url = useLocalizedUrl();

    if (customer === null) {
        return (
            <Button asChild variant="ghost" size="icon">
                <Link
                    href={url('/entrar')}
                    aria-label={t('account.login_title')}
                >
                    <User aria-hidden="true" />
                </Link>
            </Button>
        );
    }

    // Uma conta pode não ter nome (só o email): fica o ícone e o "A tua conta".
    const firstName = customer.name.trim().split(/\s+/)[0] ?? '';
    const initial = firstName.charAt(0).toLocaleUpperCase();

    return (
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    className="gap-2 px-2"
                    aria-label={
                        firstName === ''
                            ? t('account.title')
                            : `${t('account.title')}: ${customer.name}`
                    }
                >
                    <span
                        aria-hidden="true"
                        className="flex size-7 items-center justify-center rounded-full bg-primary text-sm font-semibold text-primary-foreground"
                    >
                        {initial === '' ? <User className="size-4" /> : initial}
                    </span>
                    {firstName !== '' && (
                        <span className="hidden max-w-28 truncate text-sm sm:inline">
                            {firstName}
                        </span>
                    )}
                    <ChevronDown
                        aria-hidden="true"
                        className="hidden size-4 text-muted-foreground sm:block"
                    />
                </Button>
            </DropdownMenuTrigger>
            {/* O menu abre num portal, fora do StoreLayout: o `store-theme`
                devolve-lhe as cores da montra, como no diálogo da pesquisa. */}
            <DropdownMenuContent
                align="end"
                className="store-theme w-60 bg-background text-foreground"
            >
                <DropdownMenuLabel className="font-normal">
                    <p className="truncate font-medium">
                        {firstName === ''
                            ? t('account.title')
                            : t('account.hello', { name: firstName })}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {t('account.signed_in')}
                    </p>
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild>
                    <Link href={url('/conta#account-orders')}>
                        <Package aria-hidden="true" />
                        {t('account.orders')}
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuItem asChild>
                    <Link href={url('/conta#account-details')}>
                        <UserPen aria-hidden="true" />
                        {t('account.details_title')}
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    onSelect={() => router.post(url('/conta/sair'))}
                >
                    <LogOut aria-hidden="true" />
                    {t('account.logout')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
