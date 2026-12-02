import { Link, usePage } from '@inertiajs/react';
import {
    BookUser,
    Boxes,
    Calculator,
    ExternalLink,
    Factory,
    FileText,
    FolderTree,
    LayoutGrid,
    Mail,
    Megaphone,
    MessagesSquare,
    Package,
    Palette,
    Printer,
    Settings,
    ShoppingBag,
    ShoppingCart,
    Store,
    Tags,
    TicketPercent,
    UserCog,
    Users,
    Workflow,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import type { Abilities, NavItem } from '@/types';

// Navegacao do backoffice. Cresce com as fases: carrinho e checkout Stripe
// (Fase 3), KPIs (Fase 5).
const backofficeNavItems: NavItem[] = [
    {
        title: 'Backoffice',
        href: '/admin',
        icon: LayoutGrid,
    },
    {
        title: 'Encomendas',
        href: '/admin/encomendas',
        icon: ShoppingCart,
    },
    {
        title: 'Produção',
        href: '/admin/producao',
        icon: Factory,
    },
    {
        // As mensagens da montra (contacto, interesse, peça personalizada).
        title: 'Conversas',
        href: '/admin/conversas',
        icon: MessagesSquare,
    },
    {
        title: 'Clientes',
        href: '/admin/clientes',
        icon: Users,
    },
    {
        title: 'Produtos',
        href: '/admin/produtos',
        icon: Package,
    },
    {
        // Os dois eixos de organização, lado a lado. O ícone `Tags` (plural)
        // passa para as etiquetas, que são muitas por item; a categoria, que é
        // uma só, fica com a pasta.
        title: 'Categorias',
        href: '/admin/categorias',
        icon: FolderTree,
    },
    {
        title: 'Etiquetas',
        href: '/admin/etiquetas',
        icon: Tags,
    },
    {
        title: 'Códigos',
        href: '/admin/codigos',
        icon: TicketPercent,
    },
    {
        // O mês em números, o que está agendado e a medição de cliques.
        title: 'Marketing',
        href: '/admin/marketing',
        icon: Megaphone,
    },
    {
        // A newsletter e os outros tipos de campanha (o caminho ficou).
        title: 'Campanhas',
        href: '/admin/newsletter',
        icon: Mail,
    },
    {
        // Uma pessoa por email: clientes, inscritos e quem comprou.
        title: 'Contactos',
        href: '/admin/marketing/contactos',
        icon: BookUser,
    },
    {
        // Os emails que a loja manda sozinha; nascem desligados.
        title: 'Automações',
        href: '/admin/marketing/automacoes',
        icon: Workflow,
    },
    {
        // O assunto, a introdução e o fecho dos emails da loja.
        title: 'Templates',
        href: '/admin/marketing/templates',
        icon: FileText,
    },
    {
        title: 'Materiais',
        href: '/admin/materiais',
        icon: Boxes,
    },
    {
        title: 'Cores',
        href: '/admin/cores',
        icon: Palette,
    },
    {
        title: 'Impressoras',
        href: '/admin/impressoras',
        icon: Printer,
    },
    {
        // O site público: páginas por blocos, menus, imagens e tema.
        title: 'Montra',
        href: '/admin/montra/paginas',
        icon: Store,
    },
    {
        title: 'Calculadora',
        href: '/admin/calculadora',
        icon: Calculator,
    },
    {
        // O outro balcão: os anúncios que a loja tem na Etsy. A ligação em si
        // (chaves, OAuth) fica em Definições, como os alertas.
        title: 'Etsy',
        href: '/admin/etsy/anuncios',
        icon: ShoppingBag,
    },
    {
        title: 'Definições',
        href: '/admin/definicoes',
        icon: Settings,
    },
];

const productionNavItem: NavItem = {
    title: 'Produção',
    href: '/admin/producao',
    icon: Factory,
};

const staffNavItem: NavItem = {
    title: 'Equipa',
    href: '/admin/utilizadores',
    icon: UserCog,
};

/**
 * Cada conta vê só o que pode abrir: a equipa de produção fica com o quadro, o
 * dono ganha a Equipa. Esconder aqui é conforto — o servidor dá 403 na mesma.
 */
function navItemsFor(can: Abilities): NavItem[] {
    if (can.backoffice) {
        return can.manageStaff
            ? [...backofficeNavItems, staffNavItem]
            : backofficeNavItems;
    }

    return can.production ? [productionNavItem] : [];
}

const footerNavItems: NavItem[] = [
    {
        title: 'Ver loja',
        href: '/',
        icon: ExternalLink,
    },
];

export function AppSidebar() {
    const { auth, inbox } = usePage().props;
    const items = navItemsFor(auth.can).map((item) =>
        item.href === '/admin/conversas' && inbox
            ? { ...item, badge: inbox.unread }
            : item,
    );
    const home = auth.can.backoffice ? '/admin' : '/dashboard';

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={home} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={items} />
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
