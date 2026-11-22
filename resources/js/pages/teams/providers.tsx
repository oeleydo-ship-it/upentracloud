import { Head } from '@inertiajs/react';
import {
    type ProviderAccount,
    ProviderAccountsPanel,
    type ProviderTypeOption,
} from '@/components/upentra/provider-accounts-panel';

export default function TeamProviders({
    team,
    accounts,
    types,
    can,
}: {
    team: { ulid: string; name: string };
    accounts: ProviderAccount[];
    types: ProviderTypeOption[];
    can: { manage: boolean };
}) {
    return (
        <>
            <Head title="Cloud providers" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Cloud providers
                    </h1>
                    <p className="mt-1 max-w-prose text-muted-foreground">
                        Connect your own DigitalOcean or Hetzner account to
                        create servers there. You pay the provider directly.
                    </p>
                </div>
                <ProviderAccountsPanel
                    accounts={accounts}
                    types={types}
                    baseUrl={`/teams/${team.ulid}/providers`}
                    canManage={can.manage}
                    emptyDescription="Add an API token to create servers in your own provider account."
                />
            </div>
        </>
    );
}
