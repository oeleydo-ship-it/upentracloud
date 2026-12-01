import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, CheckCircle2, ChevronRight } from 'lucide-react';
import { ProviderMark } from '@/components/upentra/provider-mark';
import { cn } from '@/lib/utils';

type ProviderCard = {
    key: string;
    name: string;
    available: boolean;
    accounts: number;
    connect: 'oauth' | 'token' | null;
};

function countLabel(count: number, noun: string): string {
    if (count === 0) {
        return `No ${noun}s`;
    }

    return `${count} ${noun}${count === 1 ? '' : 's'}`;
}

export default function ChooseProvider({
    providers,
    byo,
}: {
    providers: ProviderCard[];
    byo: { available: boolean; servers: number };
}) {
    return (
        <>
            <Head title="Bring your own server" />
            <div className="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-8 p-6 lg:p-10">
                <Link
                    href="/servers/create"
                    className="inline-flex w-fit items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground"
                >
                    <ArrowLeft className="size-4" />
                    Back to Add server
                </Link>

                <header className="text-center">
                    <h1 className="text-2xl font-bold tracking-tight lg:text-3xl">
                        Bring and manage your own server
                    </h1>
                    <p className="mt-2 text-sm text-muted-foreground">
                        Connect your own cloud provider account. Servers are
                        created in that account and you pay the provider
                        directly.
                    </p>
                </header>

                <ul className="grid gap-4 sm:grid-cols-2">
                    {providers.map((provider) => (
                        <li key={provider.key}>
                            {provider.available ? (
                                <Link
                                    href={`/servers/create/provider/${provider.key}`}
                                    className="group flex h-full items-center gap-4 rounded-xl border bg-card p-5 shadow-2xs transition-all hover:border-primary/50 hover:shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    <ProviderMark provider={provider.key} />
                                    <ProviderText
                                        name={provider.name}
                                        status={countLabel(
                                            provider.accounts,
                                            'account',
                                        )}
                                        connected={provider.accounts > 0}
                                    />
                                    <span className="ml-auto text-xs font-medium text-primary">
                                        {provider.connect === 'oauth'
                                            ? 'Authorize'
                                            : 'API token'}
                                    </span>
                                    <ChevronRight className="size-4 text-muted-foreground transition-transform group-hover:translate-x-0.5" />
                                </Link>
                            ) : (
                                <div
                                    aria-disabled="true"
                                    className="flex h-full items-center gap-4 rounded-xl border border-dashed bg-muted/30 p-5 opacity-70"
                                >
                                    <span className="grayscale">
                                        <ProviderMark provider={provider.key} />
                                    </span>
                                    <ProviderText
                                        name={provider.name}
                                        status={
                                            provider.connect === null
                                                ? 'Not supported yet'
                                                : 'Turned off on this platform'
                                        }
                                        connected={false}
                                    />
                                    <span className="ml-auto rounded-full bg-muted px-2.5 py-0.5 text-[11px] font-medium text-muted-foreground">
                                        {provider.connect === null
                                            ? 'Coming soon'
                                            : 'Unavailable'}
                                    </span>
                                </div>
                            )}
                        </li>
                    ))}

                    <li>
                        {byo.available ? (
                            <Link
                                href="/servers/create?mode=byo"
                                className="group flex h-full items-center gap-4 rounded-xl border bg-card p-5 shadow-2xs transition-all hover:border-primary/50 hover:shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                <ProviderMark provider="any" />
                                <ProviderText
                                    name="Any server"
                                    status={countLabel(byo.servers, 'server')}
                                    connected={byo.servers > 0}
                                />
                                <span className="ml-auto max-w-40 text-right text-xs text-muted-foreground">
                                    A freshly installed Ubuntu 24.04 server
                                </span>
                                <ChevronRight className="size-4 text-muted-foreground transition-transform group-hover:translate-x-0.5" />
                            </Link>
                        ) : (
                            <div
                                aria-disabled="true"
                                className="flex h-full items-center gap-4 rounded-xl border border-dashed bg-muted/30 p-5 opacity-70"
                            >
                                <ProviderMark provider="any" />
                                <ProviderText
                                    name="Any server"
                                    status="Turned off on this platform"
                                    connected={false}
                                />
                            </div>
                        )}
                    </li>
                </ul>
            </div>
        </>
    );
}

function ProviderText({
    name,
    status,
    connected,
}: {
    name: string;
    status: string;
    connected: boolean;
}) {
    return (
        <div className="min-w-0">
            <div className="font-semibold">{name}</div>
            <div
                className={cn(
                    'mt-0.5 flex items-center gap-1 text-sm',
                    connected ? 'text-emerald-600' : 'text-muted-foreground',
                )}
            >
                <CheckCircle2 className="size-3.5" />
                {status}
            </div>
        </div>
    );
}

ChooseProvider.layout = {
    breadcrumbs: [
        { title: 'Servers', href: '/servers' },
        { title: 'Add server', href: '/servers/create' },
        { title: 'Choose provider', href: '/servers/create/provider' },
    ],
};
