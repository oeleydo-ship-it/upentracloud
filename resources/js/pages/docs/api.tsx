import { Head, Link } from '@inertiajs/react';

type EndpointSpec = {
    summary: string;
    tags: string[];
    'x-ability'?: string;
    parameters?: Array<
        { name: string; in: string; required?: boolean } | { $ref: string }
    >;
    responses: Record<string, { description: string } | { $ref: string }>;
};

type OpenApiSpec = {
    info: { title: string; version: string; description: string };
    paths: Record<string, Record<string, EndpointSpec>>;
};

const methodTone: Record<string, string> = {
    get: 'bg-blue-500/10 text-blue-600 dark:text-blue-400',
    post: 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400',
    put: 'bg-amber-500/10 text-amber-600 dark:text-amber-400',
    delete: 'bg-red-500/10 text-red-600 dark:text-red-400',
};

export default function ApiDocs({
    spec,
    baseUrl,
}: {
    spec: OpenApiSpec;
    baseUrl: string;
}) {
    const entries = Object.entries(spec.paths).flatMap(([path, methods]) =>
        Object.entries(methods).map(([method, op]) => ({ path, method, op })),
    );

    return (
        <>
            <Head title="API Reference" />
            <div className="mx-auto flex max-w-5xl flex-1 flex-col gap-8 p-6 lg:p-10">
                <div className="flex flex-wrap items-start justify-between gap-4 border-b pb-6">
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            {spec.info.title}{' '}
                            <span className="ml-2 rounded bg-muted px-2 py-0.5 font-mono text-xs font-normal text-muted-foreground">
                                v{spec.info.version}
                            </span>
                        </h1>
                        <p className="mt-2 max-w-2xl text-muted-foreground">
                            {spec.info.description}
                        </p>
                        <p className="mt-3 font-mono text-xs text-muted-foreground">
                            Base URL: <span className="text-foreground">{baseUrl}</span>
                        </p>
                    </div>
                    <div className="flex items-center gap-3 text-sm">
                        <a
                            href="/docs/api.json"
                            target="_blank"
                            rel="noreferrer"
                            className="rounded-md border px-3 py-1.5 font-mono text-xs hover:bg-muted"
                        >
                            openapi.json
                        </a>
                        <Link
                            href="/settings/api-tokens"
                            className="rounded-md bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground hover:opacity-90"
                        >
                            Manage API tokens
                        </Link>
                    </div>
                </div>

                <section className="rounded-lg border bg-card p-5">
                    <h2 className="text-sm font-semibold">Authentication</h2>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Pass a Sanctum token in the{' '}
                        <code className="font-mono text-foreground">
                            Authorization: Bearer &lt;token&gt;
                        </code>{' '}
                        header. Token abilities (<code>read</code>, <code>write</code>,{' '}
                        <code>deploy</code>) are intersected with your team role.
                    </p>
                </section>

                <div className="space-y-3">
                    {entries.map(({ path, method, op }) => (
                        <div
                            key={`${method}:${path}`}
                            className="flex flex-col gap-2 rounded-lg border bg-card p-4"
                        >
                            <div className="flex flex-wrap items-center gap-3">
                                <span
                                    className={`rounded px-2 py-0.5 font-mono text-xs font-semibold uppercase ${methodTone[method] ?? 'bg-muted'}`}
                                >
                                    {method}
                                </span>
                                <code className="font-mono text-sm font-medium">
                                    {path}
                                </code>
                                {op['x-ability'] && (
                                    <span className="ml-auto rounded bg-muted px-2 py-0.5 font-mono text-xs text-muted-foreground">
                                        ability: {op['x-ability']}
                                    </span>
                                )}
                            </div>
                            <p className="text-sm text-muted-foreground">
                                {op.summary}
                            </p>
                        </div>
                    ))}
                </div>
            </div>
        </>
    );
}
