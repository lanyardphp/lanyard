import AppHeaderLayout from '@/layouts/app/app-header-layout';

export default function AppLayout({ children }: { children: React.ReactNode }) {
    return <AppHeaderLayout>{children}</AppHeaderLayout>;
}
