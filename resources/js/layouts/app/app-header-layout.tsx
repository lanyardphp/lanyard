import type { ReactNode } from 'react';
import { AppHeader } from '@/components/app-header';

export default function AppHeaderLayout({ children }: { children: ReactNode }) {
    return (
        <div className="flex min-h-svh w-full flex-col">
            <AppHeader />
            <main className="flex flex-1 flex-col">{children}</main>
        </div>
    );
}
