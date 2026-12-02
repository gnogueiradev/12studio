import { Link } from '@inertiajs/react';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import type { NavGroup, NavItem } from '@/types';

export function NavMain({ groups = [] }: { groups: NavGroup[] }) {
    const { currentUrl, isCurrentUrl } = useCurrentUrl();

    // Com `match`, as sub-páginas também acendem o item (em /admin/etsy/precos
    // o Etsy fica marcado); a fronteira é a barra, para /admin/montra não
    // apanhar um eventual /admin/montrado.
    const isActive = (item: NavItem): boolean =>
        item.match
            ? [item.match]
                  .flat()
                  .some(
                      (prefix) =>
                          currentUrl === prefix ||
                          currentUrl.startsWith(`${prefix}/`),
                  )
            : isCurrentUrl(item.href);

    return (
        <>
            {groups.map((group) => (
                <SidebarGroup key={group.label} className="px-2 py-1">
                    <SidebarGroupLabel>{group.label}</SidebarGroupLabel>
                    <SidebarMenu>
                        {group.items.map((item) => (
                            <SidebarMenuItem key={item.title}>
                                <SidebarMenuButton
                                    asChild
                                    isActive={isActive(item)}
                                    tooltip={{ children: item.title }}
                                >
                                    <Link href={item.href} prefetch>
                                        {item.icon && <item.icon />}
                                        <span>{item.title}</span>
                                    </Link>
                                </SidebarMenuButton>
                                {item.badge !== undefined && item.badge > 0 && (
                                    <SidebarMenuBadge>
                                        {item.badge}
                                        <span className="sr-only">
                                            {' '}
                                            por ler
                                        </span>
                                    </SidebarMenuBadge>
                                )}
                            </SidebarMenuItem>
                        ))}
                    </SidebarMenu>
                </SidebarGroup>
            ))}
        </>
    );
}
