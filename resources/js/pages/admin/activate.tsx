import { Head, usePage } from '@inertiajs/react';
import { AdminRoleList } from '@/components/admin-roles';

/**
 * Where the console sends someone who may take an admin role but has none
 * active: the roles they may take.
 */
export default function Activate() {
    const { adminRoles = [] } = usePage().props;

    return (
        <>
            <Head title="Activate an admin role" />
            <div className="flex flex-col gap-1.5">
                <h1 className="text-[34px] leading-[1.08]">
                    Activate an admin role
                </h1>
                <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                    None of your admin roles is active. The console opens while
                    one is.
                </p>
            </div>
            <AdminRoleList roles={adminRoles} />
        </>
    );
}
