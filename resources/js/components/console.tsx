import type { ReactNode } from 'react';
import { until } from '@/components/admin-roles';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';

/*
 * Parts the console's pages share. They live here, not in a page: a page
 * another page imports can drop out of Vite's manifest as an entry of its
 * own, and the server then can't find it.
 */

/** "10:02" today, else "2 Oct": when something happened, in the viewer's zone. */
export function when(at: string): string {
    const date = new Date(at);

    return date.toDateString() === new Date().toDateString()
        ? until(at)
        : date.toLocaleDateString([], { day: 'numeric', month: 'short' });
}

/** A grey panel named by its heading, as the Main artboard's "Waiting for you". */
export function Panel({
    title,
    aside,
    children,
}: {
    title: string;
    aside?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section
            aria-label={title}
            className="flex flex-col gap-3 rounded-panel border border-line bg-ground-2 px-5.5 py-5"
        >
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="text-xl">{title}</h2>
                {aside}
            </div>
            {children}
        </section>
    );
}

/** A date and time, "27 Nov, 10:02", in the viewer's zone. */
export function dateTime(at: string): string {
    return new Date(at).toLocaleString([], {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    });
}

/** Something typed in a terminal, inline. */
export function Code({ children }: { children: ReactNode }) {
    return (
        <code className="rounded-[5px] bg-ground-2 px-1.5 py-px font-mono text-[12.5px] text-soft">
            {children}
        </code>
    );
}

/** A checkbox with its label and a hint below it, sent as "1" when ticked. */
export function CheckboxField({
    name,
    label,
    defaultChecked = false,
    children,
}: {
    name: string;
    label: string;
    defaultChecked?: boolean;
    children: ReactNode;
}) {
    return (
        <div className="flex items-start gap-3">
            <Checkbox
                id={name}
                name={name}
                value="1"
                defaultChecked={defaultChecked}
                className="mt-0.5"
                aria-describedby={`${name}-hint`}
            />
            <div className="grid gap-1.5">
                <Label htmlFor={name}>{label}</Label>
                <p
                    id={`${name}-hint`}
                    className="text-[13px] text-muted-foreground"
                >
                    {children}
                </p>
            </div>
        </div>
    );
}
