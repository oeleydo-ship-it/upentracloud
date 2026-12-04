import { Link, usePage } from '@inertiajs/react';
import {
    ArrowRight,
    Check,
    Cloud,
    KeyRound,
    LockKeyhole,
    Server,
} from 'lucide-react';

type Modes = { managed: boolean; ownProvider: boolean; byo: boolean };

const options = [
    {
        key: 'managed',
        mode: 'managed',
        icon: Cloud,
        title: 'Managed server',
        body: 'We create and run it for you. No provider account needed, on any plan.',
        meta: 'Billed monthly per server',
        recommended: true,
    },
    {
        key: 'ownProvider',
        mode: 'own_provider',
        icon: KeyRound,
        title: 'Your provider account',
        body: 'Create it in your DigitalOcean, Hetzner or Contabo account and pay them directly.',
        meta: 'Connect an API token',
        recommended: false,
    },
    {
        key: 'byo',
        mode: 'byo',
        icon: Server,
        title: 'A server you already have',
        body: 'Any fresh Ubuntu 24.04 machine you can reach as root over SSH.',
        meta: 'Needs its IP and root SSH access',
        recommended: false,
    },
] as const;

const included = [
    'Nginx, PHP and Node.js',
    'MySQL, PostgreSQL and Redis',
    'Free HTTPS certificates',
    'Firewall and SSH hardening',
    'Push-to-deploy from Git',
    'Scheduled backups',
];

/** The Servers page before a team has any: the three ways to add one, side by side. */
export function ConnectFirstServer({ canCreate }: { canCreate: boolean }) {
    const { serverModes } = usePage().props as { serverModes?: Modes | null };
    const shown = options.filter((o) => serverModes?.[o.key] ?? true);

    return (
        <section className="overflow-hidden rounded-xl border bg-card shadow-2xs">
            <div className="flex flex-col gap-2 border-b px-6 py-6 sm:px-8">
                <span className="flex size-10 items-center justify-center rounded-lg bg-primary/10 text-primary">
                    <Server className="size-5" />
                </span>
                <h2 className="mt-2 text-xl font-semibold tracking-tight">
                    Add your first server
                </h2>
                <p className="max-w-2xl text-sm text-muted-foreground">
                    Servers run your apps, sites and databases. Choose how you
                    want to add one; Upentra installs and looks after the
                    software either way.
                </p>
            </div>

            <div className="grid gap-4 p-6 sm:p-8 md:grid-cols-3">
                {shown.map(
                    ({
                        key,
                        mode,
                        icon: Icon,
                        title,
                        body,
                        meta,
                        recommended,
                    }) => {
                        const content = (
                            <>
                                <div className="flex items-start justify-between gap-3">
                                    <span className="flex size-9 items-center justify-center rounded-md border bg-background text-foreground">
                                        <Icon className="size-[18px]" />
                                    </span>
                                    {recommended ? (
                                        <span className="rounded-full bg-primary/10 px-2 py-0.5 text-[11px] font-medium text-primary">
                                            Easiest
                                        </span>
                                    ) : null}
                                </div>
                                <div className="mt-4 flex-1">
                                    <p className="font-semibold">{title}</p>
                                    <p className="mt-1 text-sm text-muted-foreground">
                                        {body}
                                    </p>
                                </div>
                                <div className="mt-5 flex items-center justify-between border-t pt-3 text-xs text-muted-foreground">
                                    <span>{meta}</span>
                                    {canCreate ? (
                                        <ArrowRight className="size-4 text-primary transition-transform group-hover:translate-x-0.5" />
                                    ) : null}
                                </div>
                            </>
                        );

                        const className =
                            'group flex flex-col rounded-lg border bg-background p-5 text-left transition-colors';

                        return canCreate ? (
                            <Link
                                key={key}
                                href={`/servers/create?mode=${mode}`}
                                className={`${className} hover:border-primary/60 hover:bg-primary/[0.03] focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none`}
                            >
                                {content}
                            </Link>
                        ) : (
                            <div
                                key={key}
                                className={`${className} opacity-80`}
                            >
                                {content}
                            </div>
                        );
                    },
                )}
            </div>

            <div className="flex flex-col gap-4 border-t bg-muted/30 px-6 py-5 sm:px-8 lg:flex-row lg:items-center lg:justify-between">
                <ul className="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
                    {included.map((item) => (
                        <li
                            key={item}
                            className="flex items-center gap-2 text-muted-foreground"
                        >
                            <Check className="size-4 shrink-0 text-emerald-600" />
                            {item}
                        </li>
                    ))}
                </ul>
                {canCreate ? null : (
                    <p className="flex items-center gap-2 text-sm text-muted-foreground">
                        <LockKeyhole className="size-4" />
                        Ask a team owner or admin to add a server.
                    </p>
                )}
            </div>
        </section>
    );
}
