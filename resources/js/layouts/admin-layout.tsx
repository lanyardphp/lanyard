import { Link, usePage } from '@inertiajs/react';
import { CircleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { roleName, until } from '@/components/admin-roles';
import AppLogoIcon from '@/components/app-logo-icon';
import ThemeSwitch from '@/components/theme-switch';
import { Alert, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import {
    Sidebar,
    SidebarProvider,
    SidebarTrigger,
    useSidebar,
} from '@/components/ui/sidebar';
import UserMenu from '@/components/user-menu';
import { useCurrentUrl } from '@/hooks/use-current-url';

/**
 * The admin console's frame: a flat header with Lanyard's mark, the
 * issuer's host and each admin role active now with its end, then the
 * grouped nav beside the page. On a phone the nav opens as a sheet from the
 * header's menu button. The groups come from the shared `adminNav` prop,
 * already narrowed to what the admin may use. While an owner is activated
 * from the shell (break-glass), every admin sees it above the page.
 */
export default function AdminLayout({ children }: { children: ReactNode }) {
    const { adminRoles = [], breakGlass = [] } = usePage().props;

    return (
        <SidebarProvider className="flex-col">
            <header className="flex min-h-16 flex-wrap items-center gap-x-4 gap-y-3 border-b border-hairline px-4 py-2.5 sm:px-6">
                <SidebarTrigger className="md:hidden" />
                <Link
                    href="/admin"
                    aria-label="Lanyard admin, home"
                    className="flex items-center gap-2.5 rounded-md text-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                >
                    <AppLogoIcon className="size-7" />
                    <span className="font-display text-xl font-semibold">
                        Lanyard
                    </span>
                </Link>
                <span className="rounded-[6px] border border-line px-[7px] py-0.5 font-mono text-xs text-soft">
                    {typeof window === 'undefined' ? '' : window.location.host}
                </span>
                {adminRoles.map(
                    (role) =>
                        role.activeUntil !== null && (
                            <Badge key={roleName(role)}>
                                {roleName(role)} · until{' '}
                                {until(role.activeUntil)}
                            </Badge>
                        ),
                )}
                <div className="flex-1" />
                <ThemeSwitch />
                <UserMenu />
            </header>
            <div className="flex flex-1 items-start">
                <AdminNav />
                <main className="flex max-w-[1140px] min-w-0 flex-1 flex-col gap-5 px-4 pt-7 pb-14 sm:px-8">
                    {breakGlass.map((owner) => (
                        <Alert key={owner.name}>
                            <CircleAlert aria-hidden="true" />
                            <AlertTitle className="line-clamp-none">
                                Break-glass owner access for {owner.name}, until{' '}
                                {until(owner.activeUntil)}
                            </AlertTitle>
                        </Alert>
                    ))}
                    {children}
                </main>
            </div>
        </SidebarProvider>
    );
}

function AdminNav() {
    const { adminNav = [] } = usePage().props;
    const { isMobile, setOpenMobile } = useSidebar();
    const { isCurrentOrParentUrl } = useCurrentUrl();
    // The deepest link the page is under: /admin/apps/new is under Apps,
    // not Overview's /admin.
    const current = adminNav
        .flatMap((group) => group.items.map((item) => item.href))
        .filter((href) => isCurrentOrParentUrl(href))
        .sort((a, b) => b.length - a.length)[0];

    return (
        <Sidebar
            collapsible={isMobile ? 'offcanvas' : 'none'}
            className="h-auto shrink-0"
        >
            <nav aria-label="Admin" className="px-4 pt-2.5 pb-6">
                {adminNav.map((group) => (
                    <section key={group.title}>
                        <h2 className="mx-2.5 mt-4.5 mb-1.5 font-sans text-xs font-medium tracking-normal text-muted-foreground">
                            {group.title}
                        </h2>
                        <ul className="flex flex-col gap-0.5">
                            {group.items.map((item) => (
                                <li key={item.title}>
                                    <Link
                                        href={item.href}
                                        aria-current={
                                            item.href === current
                                                ? 'page'
                                                : undefined
                                        }
                                        onClick={() => setOpenMobile(false)}
                                        className="group/nav flex h-9 items-center justify-between gap-3 rounded-lg px-2.5 text-sm font-medium text-soft hover:bg-ground-2 hover:text-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring aria-[current=page]:bg-paper aria-[current=page]:text-ink aria-[current=page]:inset-ring aria-[current=page]:inset-ring-line"
                                    >
                                        {item.title}
                                        {item.count !== undefined && (
                                            <span className="font-mono text-xs text-muted-foreground group-aria-[current=page]/nav:text-link">
                                                {item.count}
                                            </span>
                                        )}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
            </nav>
        </Sidebar>
    );
}
