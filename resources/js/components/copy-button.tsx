import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useClipboard } from '@/hooks/use-clipboard';
import { cn } from '@/lib/utils';

/**
 * A small "Copy" button that says "Copied" for a moment after copying, or
 * "Select to copy" when the browser refuses the clipboard. `label` names
 * what it copies for screen readers ("Copy client ID").
 */
export default function CopyButton({
    value,
    label,
    className,
}: {
    value: string;
    label?: string;
    className?: string;
}) {
    const [, copy] = useClipboard();
    const [said, say] = useState<'Copy' | 'Copied' | 'Select to copy'>('Copy');

    useEffect(() => {
        if (said === 'Copy') {
            return;
        }

        const timer = setTimeout(() => say('Copy'), 1500);

        return () => clearTimeout(timer);
    }, [said]);

    return (
        <Button
            type="button"
            variant="outline"
            size="sm"
            aria-live="polite"
            className={cn(
                'bg-ground text-[13px] text-soft hover:bg-ground hover:text-ink',
                className,
            )}
            onClick={() =>
                void copy(value).then((copied) =>
                    say(copied ? 'Copied' : 'Select to copy'),
                )
            }
        >
            {said}
            {label && <span className="sr-only"> {label}</span>}
        </Button>
    );
}
