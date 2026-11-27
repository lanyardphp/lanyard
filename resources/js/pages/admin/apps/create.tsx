import { Head } from '@inertiajs/react';

/** Where "Add app" leads: registering an app, from the terminal for now. */
export default function Create() {
    return (
        <>
            <Head title="Add app" />
            <div className="flex flex-col gap-1.5">
                <h1 className="text-[34px] leading-[1.08]">Add app</h1>
                <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                    Register an app from the terminal:{' '}
                    <code className="rounded-[5px] bg-ground-2 px-1.5 py-px font-mono text-[12.5px] text-soft">
                        php artisan lanyard:client --help
                    </code>{' '}
                    lists what it takes.
                </p>
            </div>
        </>
    );
}
