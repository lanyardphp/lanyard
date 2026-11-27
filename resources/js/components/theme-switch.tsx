import type { LucideIcon } from 'lucide-react';
import { Monitor, Moon, Sun } from 'lucide-react';
import type { Appearance } from '@/hooks/use-appearance';
import { useAppearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';

const options: { value: Appearance; icon: LucideIcon; label: string }[] = [
    { value: 'light', icon: Sun, label: 'Light' },
    { value: 'dark', icon: Moon, label: 'Dark' },
    { value: 'system', icon: Monitor, label: 'Follow system' },
];

/**
 * Light, dark or the system's setting, as a pill of three icon buttons;
 * the pressed one fills ink. The headers carry one named "Theme"; a page
 * that repeats it gives its own a name of its own.
 */
export default function ThemeSwitch({
    label = 'Theme',
    className,
}: {
    label?: string;
    className?: string;
}) {
    const { appearance, updateAppearance } = useAppearance();

    return (
        <div
            role="group"
            aria-label={label}
            className={cn(
                'inline-flex rounded-full border border-line bg-paper p-0.5',
                className,
            )}
        >
            {options.map(({ value, icon: Icon, label }) => (
                <button
                    key={value}
                    type="button"
                    aria-label={label}
                    title={label}
                    aria-pressed={appearance === value}
                    onClick={() => updateAppearance(value)}
                    className="grid h-7 w-[30px] cursor-pointer place-items-center rounded-full text-soft transition-colors duration-150 hover:text-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring aria-pressed:bg-ink aria-pressed:text-paper"
                >
                    <Icon className="size-4" aria-hidden="true" />
                </button>
            ))}
        </div>
    );
}
