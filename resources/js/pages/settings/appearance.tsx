import { Head } from '@inertiajs/react';
import ThemeSwitch from '@/components/theme-switch';
import {
    InsetCard,
    InsetCardBody,
    InsetCardDescription,
    InsetCardHeader,
    InsetCardTitle,
} from '@/components/ui/inset-card';

export default function Appearance() {
    return (
        <>
            <Head title="Appearance settings" />

            <h1 className="sr-only">Appearance settings</h1>

            <InsetCard aria-labelledby="appearance">
                <InsetCardHeader>
                    <div>
                        <InsetCardTitle id="appearance">
                            Appearance settings
                        </InsetCardTitle>
                        <InsetCardDescription>
                            Update the appearance settings for your account
                        </InsetCardDescription>
                    </div>
                </InsetCardHeader>
                <InsetCardBody className="p-4">
                    <ThemeSwitch label="Appearance" />
                </InsetCardBody>
            </InsetCard>
        </>
    );
}
