import { usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';

export default function AppLogo() {
    const { name } = usePage().props;

    return (
        <>
            <AppLogoIcon className="size-7 shrink-0 text-foreground" />
            <div className="ml-0.5 grid flex-1 text-left text-sm">
                <span className="truncate leading-tight font-medium text-foreground">
                    {name}
                </span>
            </div>
        </>
    );
}
