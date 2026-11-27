import { usePage } from '@inertiajs/react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { UserMenuContent } from '@/components/user-menu-content';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';

/**
 * The signed-in person's menu (settings, log out) behind their initials;
 * the admin header shows their name beside them.
 */
export default function UserMenu({ withName = false }: { withName?: boolean }) {
    const { auth } = usePage().props;
    const getInitials = useInitials();

    if (!auth.user) {
        return null;
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger
                aria-label={withName ? undefined : auth.user.name}
                className={cn(
                    'flex cursor-pointer items-center gap-2.5 rounded-full text-sm font-medium text-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring',
                    withName &&
                        'h-9.5 rounded-md border border-line bg-paper pr-2.5 pl-1 hover:bg-ground-2 max-sm:pr-1',
                )}
            >
                <Avatar
                    aria-hidden="true"
                    className="size-8 rounded-full border border-hairline"
                >
                    <AvatarImage src={auth.user.avatar} alt="" />
                    <AvatarFallback className="bg-ground-2 text-xs font-semibold text-ink">
                        {getInitials(auth.user.name)}
                    </AvatarFallback>
                </Avatar>
                {withName && (
                    <span className="max-sm:sr-only">{auth.user.name}</span>
                )}
            </DropdownMenuTrigger>
            <DropdownMenuContent className="w-56" align="end">
                <UserMenuContent user={auth.user} />
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
