import { usePage } from '@inertiajs/react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { UserMenuContent } from '@/components/user-menu-content';
import { useInitials } from '@/hooks/use-initials';

/**
 * The signed-in person's menu (settings, log out) behind their initials
 * and name; on a phone the name is left to screen readers.
 */
export default function UserMenu() {
    const { auth } = usePage().props;
    const getInitials = useInitials();

    if (!auth.user) {
        return null;
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger className="flex h-9.5 cursor-pointer items-center gap-2.5 rounded-md border border-line bg-paper pr-2.5 pl-1 text-sm font-medium text-ink hover:bg-ground-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring max-sm:pr-1">
                <Avatar
                    aria-hidden="true"
                    className="size-7 rounded-full border border-hairline"
                >
                    <AvatarImage src={auth.user.avatar} alt="" />
                    <AvatarFallback className="bg-ground-2 text-xs font-semibold text-ink">
                        {getInitials(auth.user.name)}
                    </AvatarFallback>
                </Avatar>
                <span className="max-sm:sr-only">{auth.user.name}</span>
            </DropdownMenuTrigger>
            <DropdownMenuContent className="w-56" align="end">
                <UserMenuContent user={auth.user} />
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
