import { Head, Link, router } from '@inertiajs/react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { timeAgo } from '@/components/upentra/alert-badges';
import { StatusDot } from '@/components/upentra/status-dot';

type Row = {
    id: number;
    name: string;
    slug: string;
    categoryLabel: string;
    version: string;
    isActive: boolean;
    installs: number;
    updateAvailable: boolean;
    smoke: {
        status: 'passed' | 'failed' | 'running';
        message: string | null;
        finishedAt: string | null;
    } | null;
};

export default function AdminTemplates({ templates }: { templates: Row[] }) {
    return (
        <>
            <Head title="Marketplace templates" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            Marketplace templates
                        </h1>
                        <p className="mt-1 text-muted-foreground">
                            The one-click apps customers can install. Retiring
                            one hides it; installs keep running.
                        </p>
                    </div>
                    <Button asChild>
                        <Link href="/admin/templates/create">Add template</Link>
                    </Button>
                </div>

                <div className="overflow-x-auto">
                    <table className="w-full min-w-[680px] border-y bg-card text-left">
                        <thead className="text-muted-foreground">
                            <tr className="border-b">
                                <th className="px-3 py-2 font-medium">Name</th>
                                <th className="px-3 py-2 font-medium">
                                    Category
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Version
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Installs
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    Last smoke test
                                </th>
                                <th className="px-3 py-2 font-medium">
                                    <span className="sr-only">Actions</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {templates.map((t) => (
                                <tr
                                    key={t.id}
                                    className="border-b last:border-0"
                                >
                                    <td className="px-3 py-2.5">
                                        <Link
                                            href={`/admin/templates/${t.id}/edit`}
                                            className="font-medium hover:underline"
                                        >
                                            {t.name}
                                        </Link>
                                        <div className="font-mono text-xs text-muted-foreground">
                                            {t.slug}
                                        </div>
                                    </td>
                                    <td className="px-3 py-2.5 text-muted-foreground">
                                        {t.categoryLabel}
                                    </td>
                                    <td className="px-3 py-2.5 font-mono text-xs">
                                        {t.version}
                                        {t.updateAvailable ? (
                                            <Badge
                                                variant="secondary"
                                                className="ml-2 font-sans"
                                            >
                                                Update available
                                            </Badge>
                                        ) : null}
                                    </td>
                                    <td className="px-3 py-2.5 tabular-nums">
                                        {t.installs}
                                    </td>
                                    <td className="px-3 py-2.5">
                                        <StatusDot
                                            status={
                                                t.isActive ? 'ready' : 'offline'
                                            }
                                            label={
                                                t.isActive
                                                    ? 'Listed'
                                                    : 'Retired'
                                            }
                                        />
                                    </td>
                                    <td className="px-3 py-2.5 text-xs">
                                        {t.smoke === null ? (
                                            <span className="text-muted-foreground">
                                                Not run
                                            </span>
                                        ) : (
                                            <span
                                                title={
                                                    t.smoke.message ?? undefined
                                                }
                                            >
                                                <StatusDot
                                                    status={
                                                        t.smoke.status ===
                                                        'passed'
                                                            ? 'ready'
                                                            : 'failed'
                                                    }
                                                    label={
                                                        t.smoke.status ===
                                                        'passed'
                                                            ? 'Passed'
                                                            : 'Failed'
                                                    }
                                                />
                                                {t.smoke.finishedAt ? (
                                                    <span className="ml-1 text-muted-foreground">
                                                        {timeAgo(
                                                            t.smoke.finishedAt,
                                                        )}
                                                    </span>
                                                ) : null}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2.5 text-right">
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() =>
                                                router.post(
                                                    `/admin/templates/${t.id}/toggle`,
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            {t.isActive ? 'Retire' : 'Restore'}
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </>
    );
}

AdminTemplates.layout = {
    breadcrumbs: [{ title: 'Marketplace templates', href: '/admin/templates' }],
};
