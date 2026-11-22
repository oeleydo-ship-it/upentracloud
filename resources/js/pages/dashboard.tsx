import { Head, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { DeploymentTrack } from '@/components/upentra/deployment-track';
import { EmptyState } from '@/components/upentra/empty-state';
import { dashboard } from '@/routes';

export default function Dashboard() {
    const { currentTeam } = usePage().props;

    return (
        <>
            <Head title="Dashboard" />
            <div className="flex flex-1 flex-col gap-8 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        {currentTeam?.name ?? 'Dashboard'}
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Servers, apps and deployments for this team.
                    </p>
                </div>

                <EmptyState
                    title="Connect your first server"
                    description="Create a managed server, use your own provider account or connect a server you already have. You'll deploy apps to it next."
                    action={
                        <Button
                            disabled
                            title="Servers arrive in the next release"
                        >
                            Add server
                        </Button>
                    }
                />

                <section
                    aria-labelledby="how-deploys-work"
                    className="max-w-3xl rounded-lg border bg-card p-6"
                >
                    <h2
                        id="how-deploys-work"
                        className="text-base font-semibold"
                    >
                        How a deploy runs
                    </h2>
                    <p className="mt-1 text-muted-foreground">
                        Every push goes through these stages. You'll watch them
                        light up live.
                    </p>
                    <DeploymentTrack
                        className="mt-6"
                        stages={[
                            { key: 'queued', label: 'Queued', status: 'done' },
                            {
                                key: 'cloning',
                                label: 'Cloning',
                                status: 'done',
                            },
                            {
                                key: 'installing',
                                label: 'Installing',
                                status: 'done',
                            },
                            {
                                key: 'building',
                                label: 'Building',
                                status: 'running',
                            },
                            {
                                key: 'deploying',
                                label: 'Deploying',
                                status: 'pending',
                            },
                            {
                                key: 'testing',
                                label: 'Testing',
                                status: 'pending',
                            },
                            {
                                key: 'completed',
                                label: 'Live',
                                status: 'pending',
                            },
                        ]}
                    />
                </section>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard',
            href: dashboard(),
        },
    ],
};
