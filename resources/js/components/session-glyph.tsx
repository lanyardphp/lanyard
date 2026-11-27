import { cn } from '@/lib/utils';

/**
 * The seal at rest, before anyone has signed in: a paper disc in a dashed
 * line ring with the mark in off grey (the Sign-in mockup's 64 px glyph).
 */
export function NoSessionYet({ className }: { className?: string }) {
    return (
        <svg
            role="img"
            aria-label="No session yet"
            viewBox="-90 -90 180 180"
            className={cn('size-16', className)}
        >
            <circle
                r="80"
                strokeWidth="3"
                strokeDasharray="4 6"
                className="fill-paper stroke-line"
            />
            <g
                transform="translate(-51 -53) scale(1.6)"
                fill="none"
                strokeWidth="3.5"
                strokeLinecap="round"
                strokeLinejoin="round"
                className="stroke-off"
            >
                <path d="M28 44V31A4 4 0 0 1 36 31V40" />
                <path d="M22 52V31A10 10 0 0 1 42 31V48" />
                <path d="M16 57L16 47.07M16 38.14L16 31A16 16 0 0 1 48 31L48 54" />
                <path d="M10 58L10 31A22 22 0 0 1 43.17 12.04M49.52 17.69A22 22 0 0 1 54 31L54 57" />
            </g>
        </svg>
    );
}

/**
 * Asking: a dashed Signal Blue ring, always beside words that say what is
 * asked (the Never-Alone Rule).
 */
export function NeedsRecentCheck({ className }: { className?: string }) {
    return (
        <svg
            role="img"
            aria-label="Needs a recent check"
            viewBox="0 0 40 40"
            className={cn('size-10', className)}
        >
            <circle
                cx="20"
                cy="20"
                r="17"
                fill="none"
                strokeWidth="2.5"
                strokeDasharray="4 5"
                strokeLinecap="round"
                className="stroke-signal"
            />
        </svg>
    );
}

/**
 * Signed in: the seal filled Signal Blue, a deep ring inside its edge and
 * the mark in white and pale blue (the Launcher mockup's 72 px glyph).
 */
export function SignedIn({ className }: { className?: string }) {
    return (
        <svg
            role="img"
            aria-label="Signed in"
            viewBox="-90 -90 180 180"
            className={cn('size-18', className)}
        >
            <circle r="80" className="fill-signal" />
            <circle
                r="66"
                fill="none"
                strokeWidth="8"
                className="stroke-deep"
            />
            <g
                transform="translate(-51 -53) scale(1.6)"
                fill="none"
                strokeWidth="3.5"
                strokeLinecap="round"
                strokeLinejoin="round"
                className="stroke-white"
            >
                <path d="M28 44V31A4 4 0 0 1 36 31V40" />
                <path
                    d="M22 52V31A10 10 0 0 1 42 31V48"
                    className="stroke-pale"
                />
                <path d="M16 57L16 47.07M16 38.14L16 31A16 16 0 0 1 48 31L48 54" />
                <path d="M10 58L10 31A22 22 0 0 1 43.17 12.04M49.52 17.69A22 22 0 0 1 54 31L54 57" />
            </g>
        </svg>
    );
}
