import { Form, Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import type { ServerModes } from '@/types';

type SettingsProps = ServerModes & {
    waf: boolean;
    email_verification: boolean;
};

type ManagedReadiness = {
    providerAccounts: number;
    hasGlobalMarkup: boolean;
    catalogSizes: number;
};

const switches: {
    name: 'managed' | 'own_provider' | 'byo' | 'waf' | 'email_verification';
    prop: keyof SettingsProps;
    label: string;
    description: string;
}[] = [
    {
        name: 'managed',
        prop: 'managed',
        label: 'Managed servers',
        description:
            'Customers create servers in the platform’s provider accounts and pay provider price plus markup.',
    },
    {
        name: 'own_provider',
        prop: 'ownProvider',
        label: 'Own provider account',
        description:
            'Customers connect their own DigitalOcean or Hetzner token and pay the provider directly.',
    },
    {
        name: 'byo',
        prop: 'byo',
        label: 'Bring your own server',
        description:
            'Customers connect any Ubuntu 24.04 server by IP with a one-time install command.',
    },
    {
        name: 'waf',
        prop: 'waf',
        label: 'Web Application Firewall (WAF)',
        description:
            'Block common SQLi/XSS/traversal patterns and known scanner user-agents across web and API routes.',
    },
    {
        name: 'email_verification',
        prop: 'email_verification',
        label: 'Require email verification',
        description:
            'Require new accounts to verify their email address before accessing the dashboard. Off by default in local dev.',
    },
];

export default function AdminSettings({
    settings,
    managedReadiness,
}: {
    settings: SettingsProps;
    managedReadiness?: ManagedReadiness;
}) {
    return (
        <>
            <Head title="Platform settings" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Platform settings
                    </h1>
                    <p className="mt-1 max-w-prose text-muted-foreground">
                        Choose which ways customers can add servers. Turning a
                        way off hides it for new servers; existing servers keep
                        running.
                    </p>
                </div>

                <Form
                    action="/admin/settings"
                    method="put"
                    options={{ preserveScroll: true }}
                    transform={(data) => ({
                        managed: data.managed === '1',
                        own_provider: data.own_provider === '1',
                        byo: data.byo === '1',
                        waf: data.waf === '1',
                        email_verification: data.email_verification === '1',
                    })}
                    className="flex max-w-2xl flex-col gap-6"
                >
                    {({ processing }) => (
                        <>
                            <fieldset className="divide-y rounded-lg border bg-card">
                                <legend className="sr-only">
                                    Ways to add servers
                                </legend>
                                {switches.map((item) => (
                                    <label
                                        key={item.name}
                                        className="flex cursor-pointer items-start gap-4 p-5"
                                    >
                                        <input
                                            type="checkbox"
                                            name={item.name}
                                            value="1"
                                            defaultChecked={settings[item.prop]}
                                            className="mt-1 size-4 accent-[var(--signal)]"
                                        />
                                        <span className="grid gap-1">
                                            <span className="font-medium">
                                                {item.label}
                                            </span>
                                            <span className="text-muted-foreground">
                                                {item.description}
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </fieldset>
                            <div>
                                <Button disabled={processing}>
                                    Save settings
                                </Button>
                            </div>
                        </>
                    )}
                </Form>

                {managedReadiness ? (
                    <section
                        aria-labelledby="managed-readiness"
                        className="max-w-2xl rounded-lg border bg-card p-5"
                    >
                        <h2
                            id="managed-readiness"
                            className="text-base font-semibold"
                        >
                            Managed servers configuration
                        </h2>
                        <ul className="mt-3 space-y-2 text-sm text-muted-foreground">
                            <li>
                                Platform provider accounts:{' '}
                                <span className="font-medium text-foreground">
                                    {managedReadiness.providerAccounts}
                                </span>{' '}
                                (
                                <Link
                                    href="/admin/providers"
                                    className="underline"
                                >
                                    Manage tokens &amp; defaults
                                </Link>
                                )
                            </li>
                            <li>
                                Synced catalog sizes:{' '}
                                <span className="font-medium text-foreground">
                                    {managedReadiness.catalogSizes}
                                </span>
                            </li>
                            <li>
                                Global markup rule:{' '}
                                <span className="font-medium text-foreground">
                                    {managedReadiness.hasGlobalMarkup
                                        ? 'Configured'
                                        : 'Missing'}
                                </span>{' '}
                                (
                                <Link href="/admin/markup" className="underline">
                                    Configure markup
                                </Link>
                                )
                            </li>
                        </ul>
                    </section>
                ) : null}
            </div>
        </>
    );
}

AdminSettings.layout = {
    breadcrumbs: [{ title: 'Platform settings', href: '/admin/settings' }],
};
