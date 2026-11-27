import { Badge } from '@/components/ui/badge';
import type { AdminRoleTag } from '@/types';

/** A time as the console says when something ends: "11:15", in the viewer's time zone. */
export function until(at: string): string {
    return new Date(at).toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    });
}

/** "Owner", or "Access admin for Staff" for a role narrowed to one group or app. */
export function roleName(role: AdminRoleTag): string {
    return role.scope === null ? role.role : `${role.role} for ${role.scope}`;
}

/** The admin roles someone may take, each saying whether it's active and until when. */
export function AdminRoleList({ roles }: { roles: AdminRoleTag[] }) {
    return (
        <ul
            aria-label="Your admin roles"
            className="flex max-w-xl flex-col divide-y divide-hairline rounded-card border border-line bg-paper"
        >
            {roles.map((role) => (
                <li
                    key={roleName(role)}
                    className="flex items-center justify-between gap-3 px-4 py-3 text-sm"
                >
                    <span className="font-medium">{roleName(role)}</span>
                    {role.activeUntil === null ? (
                        <Badge variant="outline">Not active</Badge>
                    ) : (
                        <Badge>Active until {until(role.activeUntil)}</Badge>
                    )}
                </li>
            ))}
        </ul>
    );
}
