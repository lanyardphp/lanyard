import RidgeField from '@/components/ridge-field';
import TenantMark from '@/components/tenant-mark';
import ThemeSwitch from '@/components/theme-switch';
import type { AuthLayoutProps } from '@/types';

/**
 * The sign-in pages: whose sign-in this is and the theme switch above a
 * paper card, the host and "Runs on Lanyard" below it. The sign-in page
 * itself stands on the ridge field. Pages that draw their own heading (the
 * challenge) leave the title out.
 */
export default function AuthSimpleLayout({
    children,
    title,
    description,
    ridge = false,
}: AuthLayoutProps) {
    return (
        <div className="relative flex min-h-svh flex-col overflow-hidden">
            {ridge && <RidgeField />}

            <header className="relative flex items-center justify-between gap-3 px-4 py-5 sm:px-6">
                <TenantMark />
                <ThemeSwitch />
            </header>

            <main className="relative grid flex-1 place-items-center px-4 pt-6 pb-10">
                <div className="w-full max-w-[400px] rounded-card border border-line bg-paper px-6 pt-8 pb-7 text-card-foreground shadow-float sm:px-7">
                    {title && (
                        <div className="mb-6 space-y-2 text-center">
                            <h1 className="text-[28px] leading-tight font-medium">
                                {title}
                            </h1>
                            {description && (
                                <p className="text-[15px] text-balance text-muted-foreground">
                                    {description}
                                </p>
                            )}
                        </div>
                    )}
                    {children}
                </div>
            </main>

            <footer className="relative flex flex-wrap justify-center gap-x-5 gap-y-2 px-6 pt-4 pb-6 text-[13px] text-muted-foreground">
                <span className="font-mono text-xs">
                    {typeof window === 'undefined' ? '' : window.location.host}
                </span>
                <span>Runs on Lanyard</span>
            </footer>
        </div>
    );
}
