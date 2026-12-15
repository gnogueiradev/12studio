import { Link, usePage } from '@inertiajs/react';
import {
    BarChart3,
    Boxes,
    Calculator,
    ExternalLink,
    Factory,
    FileText,
    FolderTree,
    Gift,
    Images,
    LayoutGrid,
    Mail,
    Megaphone,
    MessagesSquare,
    Package,
    Palette,
    Printer,
    Send,
    Settings,
    ShoppingBag,
    ShoppingBasket,
    ShoppingCart,
    Star,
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
import type { Abilities, NavGroup, NavItem } from '@/types';

// Navegação do backoffice, por grupos. Cada item tem um `match`: o prefixo em
// que fica marcado como ativo (as sub-páginas também contam). O «Backoffice»
// não tem, para só acender na própria página.
const productionNavItem: NavItem = {
    title: 'Produção',
    href: '/admin/producao',
    match: '/admin/producao',
    icon: Factory,
};

const staffNavItem: NavItem = {
    title: 'Equipa',
    href: '/admin/utilizadores',
    match: '/admin/utilizadores',
    icon: UserCog,
};

const backofficeNavGroups: NavGroup[] = [
    {
        label: 'Início',
        items: [
            {
                title: 'Backoffice',
                href: '/admin',
                icon: LayoutGrid,
            },
        ],
    },
    {
        label: 'Vendas',
        items: [
            {
                title: 'Encomendas',
                href: '/admin/encomendas',
                match: '/admin/encomendas',
                icon: ShoppingCart,
            },
            {
                title: 'Carrinhos abandonados',
                href: '/admin/carrinhos',
                match: '/admin/carrinhos',
                icon: ShoppingBasket,
            },
            productionNavItem,
            {
                // As mensagens da montra (contacto, interesse, peça personalizada).
                title: 'Conversas',
                href: '/admin/conversas',
                match: '/admin/conversas',
                icon: MessagesSquare,
            },
            {
                // Toda a gente que a loja conhece: com ficha, que só compraram ou só newsletter.
                title: 'Clientes',
                href: '/admin/clientes',
                match: '/admin/clientes',
                icon: Users,
            },
        ],
    },
    {
        label: 'Catálogo',
        items: [
            {
                title: 'Produtos',
                href: '/admin/produtos',
                match: '/admin/produtos',
                icon: Package,
            },
            {
                // Todas as imagens da loja: a biblioteca (montra, emails,
                // logótipo) e as fotografias dos produtos.
                title: 'Media',
                href: '/admin/media',
                match: '/admin/media',
                icon: Images,
            },
            {
                title: 'Avaliações',
                href: '/admin/avaliacoes',
                match: '/admin/avaliacoes',
                icon: Star,
            },
            {
                // Os dois eixos de organização, lado a lado. O ícone `Tags`
                // (plural) passa para as etiquetas, que são muitas por item; a
                // categoria, que é uma só, fica com a pasta.
                title: 'Categorias',
                href: '/admin/categorias',
                match: '/admin/categorias',
                icon: FolderTree,
            },
            {
                title: 'Etiquetas',
                href: '/admin/etiquetas',
                match: '/admin/etiquetas',
                icon: Tags,
            },
            {
                title: 'Códigos',
                href: '/admin/codigos',
                match: '/admin/codigos',
                icon: TicketPercent,
            },
            {
                // Campanhas de brinde por valor de compra.
                title: 'Brindes',
                href: '/admin/brindes',
                match: '/admin/brindes',
                icon: Gift,
            },
        ],
    },
    {
        label: 'Marketing',
        items: [
            {
                // O mês em números, o que está agendado e a medição de
                // cliques. Sem `match`: as outras páginas de /admin/marketing
                // (Automações, Templates) têm item próprio.
                title: 'Painel',
                href: '/admin/marketing',
                icon: Megaphone,
            },
            {
                // Quantas pessoas entram na loja, por onde andam e onde
                // desistem (só números totais).
                title: 'Visitas',
                href: '/admin/marketing/estatisticas',
                match: '/admin/marketing/estatisticas',
                icon: BarChart3,
            },
            {
                // Tudo o que a loja mandou, família a família.
                title: 'Emails enviados',
                href: '/admin/marketing/emails',
                match: '/admin/marketing/emails',
                icon: Send,
            },
            {
                // A newsletter e os outros tipos de campanha (o caminho ficou).
                title: 'Campanhas',
                href: '/admin/newsletter',
                match: '/admin/newsletter',
                icon: Mail,
            },
            {
                // Os emails que a loja manda sozinha; nascem desligados.
                title: 'Automações',
                href: '/admin/marketing/automacoes',
                match: '/admin/marketing/automacoes',
                icon: Workflow,
            },
            {
                // O assunto, a introdução e o fecho dos emails da loja.
                title: 'Templates',
                href: '/admin/marketing/templates',
                match: '/admin/marketing/templates',
                icon: FileText,
            },
        ],
    },
    {
        label: 'Oficina',
        items: [
            {
                title: 'Materiais',
                href: '/admin/materiais',
                match: '/admin/materiais',
                icon: Boxes,
            },
            {
                title: 'Cores',
                href: '/admin/cores',
                match: '/admin/cores',
                icon: Palette,
            },
            {
                title: 'Impressoras',
                href: '/admin/impressoras',
                match: '/admin/impressoras',
                icon: Printer,
            },
            {
                title: 'Calculadora',
                href: '/admin/calculadora',
                match: '/admin/calculadora',
                icon: Calculator,
            },
        ],
    },
    {
        label: 'Canais',
        items: [
            {
                // O site público: páginas por blocos, menus e tema (as imagens
                // estão na Media).
                title: 'Montra',
                href: '/admin/montra/paginas',
                match: '/admin/montra',
                icon: Store,
            },
            {
                // O outro balcão: os anúncios que a loja tem na Etsy. A ligação
                // em si (chaves, OAuth) fica em Definições, como os alertas.
                title: 'Etsy',
                href: '/admin/etsy/anuncios',
                match: '/admin/etsy',
                icon: ShoppingBag,
            },
        ],
    },
    {
        label: 'Sistema',
        items: [
            {
                title: 'Definições',
                href: '/admin/definicoes',
                // O perfil, a segurança e a aparência (/settings/*) estão no
                // menu das Definições, por isso o item fica aceso lá também.
                // Só quem tem o backoffice vê este item.
                match: ['/admin/definicoes', '/settings'],
                icon: Settings,
            },
        ],
    },
];

/**
 * Cada conta vê só o que pode abrir: a equipa de produção fica com o quadro, o
 * dono ganha a Equipa. Esconder aqui é conforto — o servidor dá 403 na mesma.
 */
function navGroupsFor(can: Abilities): NavGroup[] {
    if (can.backoffice) {
        return can.manageStaff
            ? backofficeNavGroups.map((group) =>
                  group.label === 'Sistema'
                      ? { ...group, items: [...group.items, staffNavItem] }
                      : group,
              )
            : backofficeNavGroups;
    }

    return can.production
        ? [{ label: 'Produção', items: [productionNavItem] }]
        : [];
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
    const groups = navGroupsFor(auth.can).map((group) => ({
        ...group,
        items: group.items.map((item) =>
            item.href === '/admin/conversas' && inbox
                ? { ...item, badge: inbox.unread }
                : item,
        ),
    }));
    const homeHref = auth.can.backoffice ? '/admin' : '/dashboard';

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={homeHref} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent className="scrollbar-subtle">
                <NavMain groups={groups} />
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
