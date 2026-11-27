import { Head, usePage } from '@inertiajs/react';
import { AdminRoleList } from '@/components/admin-roles';

/** The console's first page: the admin roles this admin may take, and which are active. */
export default function Home() {
    const { adminRoles = [] } = usePage().props;

    return (
        <>
            <Head title="Overview" />
            <div className="flex flex-col gap-1.5">
                <h1 className="text-[34px] leading-[1.08]">Overview</h1>
                <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                    The admin roles you may take here, and until when each
                    active one lasts.
                </p>
            </div>
            <AdminRoleList roles={adminRoles} />
        </>
    );
}
