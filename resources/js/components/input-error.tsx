import { CircleAlert } from 'lucide-react';
import type { HTMLAttributes } from 'react';
import { cn } from '@/lib/utils';

/**
 * A field's error in ink words after a glyph, never red. Give it an id and
 * point the field at it with aria-describedby, beside aria-invalid.
 */
export default function InputError({
    message,
    className = '',
    ...props
}: HTMLAttributes<HTMLParagraphElement> & { message?: string }) {
    return message ? (
        <p
            {...props}
            className={cn(
                'flex items-start gap-1.5 text-sm text-foreground',
                className,
            )}
        >
            <CircleAlert
                className="mt-0.5 size-4 shrink-0"
                aria-hidden="true"
            />
            {message}
        </p>
    ) : null;
}
