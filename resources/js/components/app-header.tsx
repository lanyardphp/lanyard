import { Link } from '@inertiajs/react';
import TenantMark from '@/components/tenant-mark';
import ThemeSwitch from '@/components/theme-switch';
import UserMenu from '@/components/user-menu';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { agents, dashboard } from '@/routes';
import { edit as editSecurity } from '@/routes/security';

const items = [
    { title: 'Your apps', href: dashboard(), prefetch: true },
    // Security asks for a recent sign-in: prefetching it on hover could start
    // that step-up and replace the page the person was meant to return to.
    { title: 'Security', href: editSecurity(), prefetch: false },
    { title: 'Agents', href: agents(), prefetch: true },
];

/**
 * The header on a person's own pages: whose sign-in this is, their pages
 * (the open one underlined in Signal Blue), the theme switch and their
 * menu. On a phone the links take a row of their own.
 */
export function AppHeader() {
    const { isCurrentUrl } = useCurrentUrl();

    return (
        <header className="flex flex-wrap items-center gap-x-7 border-b border-hairline px-4 sm:px-6">
            <div className="flex h-16 items-center">
                <TenantMark />
            </div>
            <nav
                aria-label="Account"
                className="order-last flex w-full flex-wrap gap-x-6 md:order-none md:w-auto"
            >
                {items.map(({ title, href, prefetch }) => (
                    <Link
                        key={title}
                        href={href}
                        prefetch={prefetch}
                        aria-current={isCurrentUrl(href) ? 'page' : undefined}
                        className="-mb-px inline-flex h-12 items-center border-b-2 border-transparent text-[15px] font-medium text-soft transition-colors duration-150 hover:text-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring aria-[current=page]:border-signal aria-[current=page]:text-ink md:h-16"
                    >
                        {title}
                    </Link>
                ))}
            </nav>
            <div className="ml-auto flex h-16 items-center gap-3">
                <ThemeSwitch />
                <UserMenu />
            </div>
        </header>
    );
}
