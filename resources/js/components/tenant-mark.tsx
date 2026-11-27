import { usePage } from '@inertiajs/react';

/**
 * Whose sign-in this is, on the pages people see: an initial tile and the
 * app's name (APP_NAME). The admin shows Lanyard's own mark instead.
 */
export default function TenantMark() {
    const { name } = usePage().props;

    return (
        <div className="flex items-center gap-2.5">
            <span
                aria-hidden="true"
                className="grid size-8 place-items-center rounded-[9px] bg-ink text-[15px] font-semibold text-paper"
            >
                {name.charAt(0).toUpperCase()}
            </span>
            <span className="text-base font-semibold">{name}</span>
        </div>
    );
}
