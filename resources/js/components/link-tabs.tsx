import { Link } from '@inertiajs/react';
import type { ComponentProps, ReactNode } from 'react';
import { cn } from '@/lib/utils';

/*
 * Links that say which one is open with aria-current: tabs for a page's
 * sections, chips for a list's filters. Each is a link to its own URL, so
 * the browser's back button and a shared link land on the same view.
 */

type LinkProps = ComponentProps<typeof Link> & { current: boolean };

const focus =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring';

export function Tabs({ className, ...props }: ComponentProps<'nav'>) {
    return (
        <nav
            className={cn(
                'flex flex-wrap gap-x-6 border-b border-hairline',
                className,
            )}
            {...props}
        />
    );
}

export function Tab({ current, className, ...props }: LinkProps) {
    return (
        <Link
            aria-current={current ? 'page' : undefined}
            className={cn(
                '-mb-px inline-flex h-11 items-center border-b-2 border-transparent px-0.5 text-sm font-medium text-soft hover:text-ink aria-[current=page]:border-signal aria-[current=page]:text-ink',
                focus,
                className,
            )}
            {...props}
        />
    );
}

export function Chips({ className, ...props }: ComponentProps<'nav'>) {
    return (
        <nav className={cn('flex flex-wrap gap-1.5', className)} {...props} />
    );
}

export function Chip({
    current,
    count,
    className,
    children,
    ...props
}: LinkProps & { count?: ReactNode }) {
    return (
        <Link
            aria-current={current ? 'page' : undefined}
            className={cn(
                'group inline-flex h-8 items-center gap-2 rounded-full border border-line bg-paper px-3 text-[13px] font-medium text-soft hover:text-ink aria-[current=page]:border-signal aria-[current=page]:text-ink aria-[current=page]:inset-ring aria-[current=page]:inset-ring-signal',
                focus,
                className,
            )}
            {...props}
        >
            {children}
            {count !== undefined && (
                <span className="font-mono text-xs text-muted-foreground group-aria-[current=page]:text-link">
                    {count}
                </span>
            )}
        </Link>
    );
}
