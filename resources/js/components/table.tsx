import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

/**
 * A table on paper with hairline rules. It scrolls sideways inside a
 * labelled region rather than widening the page, and the region takes
 * keyboard focus so it can be scrolled without a mouse.
 */
export default function Table({
    label,
    className,
    ...props
}: ComponentProps<'table'> & { label: string }) {
    return (
        <div
            role="region"
            aria-label={label}
            tabIndex={0}
            className="overflow-x-auto rounded-card border border-line bg-paper focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
        >
            <table
                className={cn(
                    'w-full border-collapse text-[13.5px] text-soft [&_td]:border-b [&_td]:border-hairline [&_td]:px-3.5 [&_td]:py-3 [&_th]:border-b [&_th]:border-hairline [&_th]:bg-ground-2 [&_th]:px-3.5 [&_th]:py-2.5 [&_th]:text-left [&_th]:text-xs [&_th]:font-medium [&_th]:whitespace-nowrap [&_th]:text-muted-foreground [&_tr:last-child_td]:border-b-0',
                    className,
                )}
                {...props}
            />
        </div>
    );
}
