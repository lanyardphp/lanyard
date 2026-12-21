import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** A date the date input gives ("2026-12-10") as the end of that day in the viewer's zone, as a moment. */
function endOfDay(date: string): string {
    const [year, month, day] = date.split('-').map(Number);

    return new Date(year, month - 1, day, 23, 59, 59).toISOString();
}

/** Today in the viewer's zone, as the date input writes it. */
export function today(): string {
    const now = new Date();

    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

/** The end of the day the form's "until" names, or nothing for none. */
export function untilEndOfDay(data: Record<string, unknown>): {
    until: string | null;
} {
    return {
        until:
            typeof data.until === 'string' && data.until !== ''
                ? endOfDay(data.until)
                : null,
    };
}

/**
 * The optional last day of some access, as a date input named "until",
 * which the form sends through untilEndOfDay(); its error, by `${id}-error`,
 * goes where the form shows the others.
 */
export default function UntilField({
    id,
    error,
}: {
    id: string;
    error?: string;
}) {
    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id}>Until (optional)</Label>
            <Input
                id={id}
                name="until"
                type="date"
                min={today()}
                className="w-auto"
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? `${id}-error` : undefined}
            />
        </div>
    );
}
