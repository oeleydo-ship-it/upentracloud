import { Head, router } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import {
    type ProviderAccount,
    ProviderAccountsPanel,
    type ProviderTypeOption,
} from '@/components/upentra/provider-accounts-panel';

export default function AdminProviders({
    accounts,
    types,
}: {
    accounts: ProviderAccount[];
    types: ProviderTypeOption[];
}) {
    return (
        <>
            <Head title="Platform providers" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            Platform providers
                        </h1>
                        <p className="mt-1 max-w-prose text-muted-foreground">
                            Managed servers are created in these accounts.
                            Customers never see the tokens.
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        onClick={() =>
                            router.post(
                                '/admin/providers/sync',
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        Refresh regions and prices
                    </Button>
                </div>
                <ProviderAccountsPanel
                    accounts={accounts}
                    types={types}
                    baseUrl="/admin/providers"
                    canManage
                    emptyDescription="Connect a platform account to offer managed servers."
                />
            </div>
        </>
    );
}

AdminProviders.layout = {
    breadcrumbs: [{ title: 'Platform providers', href: '/admin/providers' }],
};
