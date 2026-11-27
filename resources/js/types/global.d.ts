import type { AdminRoleTag, BreakGlass } from '@/types/admin';
import type { Auth } from '@/types/auth';
import type { AdminNavGroup } from '@/types/navigation';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            adminNav?: AdminNavGroup[];
            adminRoles?: AdminRoleTag[];
            breakGlass?: BreakGlass[];
            [key: string]: unknown;
        };
    }
}
