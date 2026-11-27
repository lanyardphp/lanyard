import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

export type WireLine = {
    /** A time, shown in its own column when any line has one. */
    at?: string;
    /** The verb or status code; "·" for a quiet line. */
    key: string;
    text: string;
    /** "ok" for a successful response (the only green), "quiet" for a note. */
    tone?: 'ok' | 'quiet';
};

/**
 * What went over the wire, as a dark strip in both themes: a caption row,
 * then one line per step in mono, with the verb in its own column.
 */
export default function WireStrip({
    label,
    caption = 'On the wire',
    time,
    lines,
    className,
    ...props
}: ComponentProps<'div'> & {
    /** The strip's accessible name, e.g. "Recent deliveries to Billing". */
    label: string;
    caption?: string;
    time?: string;
    lines: WireLine[];
}) {
    const timed = lines.some((line) => line.at !== undefined);

    return (
        <div
            role="group"
            aria-label={label}
            className={cn(
                'min-w-0 rounded-field bg-wire-ground px-4 pt-3 pb-3.5 font-mono text-[12.5px] leading-[1.7] text-wire-ink',
                className,
            )}
            {...props}
        >
            <div className="mb-2 flex justify-between gap-3 font-sans text-xs text-wire-dim">
                <span>{caption}</span>
                {time && <span className="font-mono">{time}</span>}
            </div>
            <ol>
                {lines.map((line, index) => (
                    <li
                        key={index}
                        className={cn(
                            'grid gap-x-2.5 wrap-anywhere',
                            timed
                                ? 'grid-cols-[4.2em_4.4em_1fr]'
                                : 'grid-cols-[4.4em_1fr]',
                        )}
                    >
                        {timed && (
                            <span className="text-wire-dim">{line.at}</span>
                        )}
                        <span
                            className={
                                line.tone === 'quiet'
                                    ? 'text-wire-dim'
                                    : 'text-wire-key'
                            }
                        >
                            {line.key}
                        </span>
                        <span
                            className={cn(
                                line.tone === 'ok' && 'text-wire-ok',
                                line.tone === 'quiet' && 'text-wire-dim',
                            )}
                        >
                            {line.text}
                        </span>
                    </li>
                ))}
            </ol>
        </div>
    );
}
