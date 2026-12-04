import { Head } from '@inertiajs/react';
import {
    type ProviderAccount,
    ProviderAccountsPanel,
    type ProviderTypeOption,
} from '@/components/upentra/provider-accounts-panel';
import { TeamSettingsTabs } from '@/components/upentra/team-settings-tabs';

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
            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-6 lg:p-8">
                <TeamSettingsTabs team={team} active="providers" />
                <div>
                    <h2 className="text-lg font-semibold">Cloud providers</h2>
                    <p className="mt-1 max-w-prose text-sm text-muted-foreground">
                        Connect your own DigitalOcean, Hetzner or Contabo
                        account to create servers there. You pay the provider
                        directly.
                    </p>
                </div>
                <ProviderAccountsPanel
                    accounts={accounts}
                    types={types}
                    baseUrl={`/teams/${team.ulid}/providers`}
                    canManage={can.manage}
                    emptyDescription="Add your API credentials to create servers in your own provider account."
                />
            </div>
        </>
    );
}
