import { CircleCheck } from 'lucide-react';
import { cn } from '@/lib/utils';

/**
 * A flashed status ("We've emailed you a link", "Saved"), as an ink note
 * with a tick, never green. It's announced to screen readers when it appears.
 */
export default function StatusMessage({
    children,
    className,
}: {
    children: React.ReactNode;
    className?: string;
}) {
    return (
        <div
            role="status"
            className={cn(
                'flex items-start gap-2 rounded-field border border-line bg-paper px-3 py-2 text-sm text-foreground',
                className,
            )}
        >
            <CircleCheck
                className="mt-0.5 size-4 shrink-0"
                aria-hidden="true"
            />
            <p>{children}</p>
        </div>
    );
}
