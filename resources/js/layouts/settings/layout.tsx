import type { PropsWithChildren } from 'react';
import Heading from '@/components/heading';
import { Tab, Tabs } from '@/components/link-tabs';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { edit as editAppearance } from '@/routes/appearance';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';

const sections = [
    { title: 'Profile', href: edit() },
    { title: 'Security', href: editSecurity() },
    { title: 'Appearance', href: editAppearance() },
];

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentOrParentUrl } = useCurrentUrl();

    return (
        <div className="mx-auto w-full max-w-3xl px-4 py-6 sm:px-6">
            <Heading
                title="Settings"
                description="Manage your profile and account settings"
            />

            <Tabs aria-label="Settings" className="mb-6">
                {sections.map(({ title, href }) => (
                    <Tab
                        key={title}
                        href={href}
                        current={isCurrentOrParentUrl(href)}
                    >
                        {title}
                    </Tab>
                ))}
            </Tabs>

            <section className="space-y-6">{children}</section>
        </div>
    );
}
