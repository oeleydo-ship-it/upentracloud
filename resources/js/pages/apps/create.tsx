import { Head, Link, useForm } from '@inertiajs/react';
import { Github } from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState } from '@/components/upentra/empty-state';
import {
    PlanLimitAlert,
    type QuotaStatus,
} from '@/components/upentra/plan-limit-alert';
import { cn } from '@/lib/utils';
import type { Option } from '@/types/apps';

type Repository = { fullName: string; private: boolean; defaultBranch: string };
type Source = 'github' | 'url';

const selectClass = 'h-9 w-full rounded-md border border-input bg-card px-2';

async function getJson<T>(url: string): Promise<T> {
    const response = await fetch(url, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });
    const body = await response.json();

    if (!response.ok) {
        throw new Error(body.message ?? "Couldn't reach GitHub.");
    }

    return body as T;
}

export default function CreateApp({
    servers,
    types,
    github,
    quota,
}: {
    servers: { ulid: string; name: string }[];
    types: Option[];
    github: { username: string } | null;
    quota?: QuotaStatus;
}) {
    const [source, setSource] = useState<Source>(github ? 'github' : 'url');
    const [repositories, setRepositories] = useState<Repository[] | null>(null);
    const [branches, setBranches] = useState<string[]>([]);
    const [githubError, setGithubError] = useState<string | null>(null);
    const form = useForm({
        name: '',
        server: servers[0]?.ulid ?? '',
        type: 'auto',
        repository_url: '',
        repository_full_name: '',
        branch: 'main',
    });
    const { data, setData, errors, processing } = form;
    const billingErrors = errors as Record<string, string | undefined>;

    useEffect(() => {
        if (source !== 'github' || repositories !== null) {
            return;
        }

        getJson<{ repositories: Repository[] }>('/github/repositories')
            .then((body) => setRepositories(body.repositories))
            .catch((error: Error) => setGithubError(error.message));
    }, [source, repositories]);

    const pickRepository = (fullName: string) => {
        const repo = repositories?.find((r) => r.fullName === fullName);
        setBranches([]);
        setData((d) => ({
            ...d,
            repository_full_name: fullName,
            repository_url: repo ? `git@github.com:${repo.fullName}.git` : '',
            branch: repo?.defaultBranch ?? 'main',
            name:
                d.name ||
                (repo?.fullName.split('/')[1] ?? '')
                    .toLowerCase()
                    .replace(/[^a-z0-9-]+/g, '-')
                    .replace(/^-+|-+$/g, '')
                    .slice(0, 50),
        }));

        if (repo) {
            getJson<{ branches: string[] }>(
                `/github/repositories/${repo.fullName}/branches`,
            )
                .then((body) => setBranches(body.branches))
                .catch(() => setBranches([repo.defaultBranch]));
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((d) => ({
            ...d,
            repository_full_name:
                source === 'github' ? d.repository_full_name : null,
        }));
        form.post('/apps');
    };

    if (servers.length === 0) {
        return (
            <>
                <Head title="New app" />
                <div className="p-6 lg:p-8">
                    <EmptyState
                        title="You need a ready server first"
                        description="Apps run on one of your servers. Add one, and come back once its setup has finished."
                        action={
                            <Button asChild>
                                <Link href="/servers/create">Add server</Link>
                            </Button>
                        }
                    />
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="New app" />
            <form
                onSubmit={submit}
                className="flex max-w-2xl flex-1 flex-col gap-8 p-6 lg:p-8"
            >
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        New app
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Point Upentra at a repository. Each push to the branch
                        can deploy it.
                    </p>
                </div>

                {quota?.reached ? <PlanLimitAlert quota={quota} /> : null}

                <fieldset className="flex flex-col gap-4">
                    <legend className="mb-3 text-base font-semibold">
                        Source
                    </legend>
                    <div
                        role="radiogroup"
                        aria-label="Where the code is"
                        className="inline-flex w-fit rounded-md border p-0.5"
                    >
                        {(
                            [
                                ['github', 'GitHub'],
                                ['url', 'Git URL'],
                            ] as [Source, string][]
                        ).map(([value, label]) => (
                            <button
                                key={value}
                                type="button"
                                role="radio"
                                aria-checked={source === value}
                                onClick={() => setSource(value)}
                                className={cn(
                                    'rounded px-3 py-1 text-sm',
                                    source === value
                                        ? 'bg-foreground text-background'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {label}
                            </button>
                        ))}
                    </div>

                    {source === 'github' && !github ? (
                        <div className="flex flex-col items-start gap-3 rounded-lg border bg-card p-4">
                            <p>
                                Connect GitHub to pick a repository. Upentra
                                adds a read-only deploy key and a push webhook
                                to the repository you choose.
                            </p>
                            <Button asChild variant="outline">
                                <a href="/auth/github">
                                    <Github aria-hidden />
                                    Connect GitHub
                                </a>
                            </Button>
                        </div>
                    ) : null}

                    {source === 'github' && github ? (
                        <div className="grid gap-4 sm:grid-cols-[1fr_12rem]">
                            <div className="grid gap-2">
                                <Label htmlFor="repository">Repository</Label>
                                <select
                                    id="repository"
                                    value={data.repository_full_name}
                                    onChange={(e) =>
                                        pickRepository(e.target.value)
                                    }
                                    disabled={repositories === null}
                                    className={selectClass}
                                >
                                    <option value="">
                                        {repositories === null
                                            ? 'Loading your repositories…'
                                            : 'Choose a repository'}
                                    </option>
                                    {repositories?.map((r) => (
                                        <option
                                            key={r.fullName}
                                            value={r.fullName}
                                        >
                                            {r.fullName}
                                            {r.private ? ' (private)' : ''}
                                        </option>
                                    ))}
                                </select>
                                <InputError
                                    message={
                                        githubError ??
                                        errors.repository_full_name ??
                                        errors.repository_url
                                    }
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="branch">Branch</Label>
                                <select
                                    id="branch"
                                    value={data.branch}
                                    onChange={(e) =>
                                        setData('branch', e.target.value)
                                    }
                                    className={selectClass}
                                >
                                    {(branches.length > 0
                                        ? branches
                                        : [data.branch]
                                    ).map((b) => (
                                        <option key={b} value={b}>
                                            {b}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.branch} />
                            </div>
                        </div>
                    ) : null}

                    {source === 'url' ? (
                        <div className="grid gap-4 sm:grid-cols-[1fr_12rem]">
                            <div className="grid gap-2">
                                <Label htmlFor="repository_url">
                                    Repository URL
                                </Label>
                                <Input
                                    id="repository_url"
                                    value={data.repository_url}
                                    onChange={(e) =>
                                        setData(
                                            'repository_url',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="https://github.com/acme/shop.git"
                                    className="font-mono text-sm"
                                    autoComplete="off"
                                    spellCheck={false}
                                />
                                <p className="text-xs text-muted-foreground">
                                    Public repositories work as they are. For a
                                    private one, add the app's deploy key to it
                                    after creating the app.
                                </p>
                                <InputError message={errors.repository_url} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="branch_url">Branch</Label>
                                <Input
                                    id="branch_url"
                                    value={data.branch}
                                    onChange={(e) =>
                                        setData('branch', e.target.value)
                                    }
                                    className="font-mono text-sm"
                                    autoComplete="off"
                                    spellCheck={false}
                                />
                                <InputError message={errors.branch} />
                            </div>
                        </div>
                    ) : null}
                </fieldset>

                <fieldset className="grid gap-4 sm:grid-cols-2">
                    <legend className="mb-3 text-base font-semibold">
                        App
                    </legend>
                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <Input
                            id="name"
                            value={data.name}
                            onChange={(e) =>
                                setData('name', e.target.value.toLowerCase())
                            }
                            placeholder="shop"
                            autoComplete="off"
                            spellCheck={false}
                        />
                        <InputError message={errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="server">Server</Label>
                        <select
                            id="server"
                            value={data.server}
                            onChange={(e) => setData('server', e.target.value)}
                            className={selectClass}
                        >
                            {servers.map((s) => (
                                <option key={s.ulid} value={s.ulid}>
                                    {s.name}
                                </option>
                            ))}
                        </select>
                        <InputError message={errors.server} />
                    </div>
                    <div className="grid gap-2 sm:col-span-2">
                        <Label htmlFor="type">Type</Label>
                        <select
                            id="type"
                            value={data.type}
                            onChange={(e) => setData('type', e.target.value)}
                            className={cn(selectClass, 'sm:max-w-xs')}
                        >
                            {types.map((t) => (
                                <option key={t.value} value={t.value}>
                                    {t.label}
                                </option>
                            ))}
                        </select>
                        <p className="text-xs text-muted-foreground">
                            Detect automatically reads the repository on the
                            first deploy. You can change it later.
                        </p>
                        <InputError message={errors.type} />
                    </div>
                </fieldset>

                <PlanLimitAlert message={billingErrors.plan} />

                <div>
                    <Button disabled={processing}>Create app</Button>
                </div>
            </form>
        </>
    );
}

CreateApp.layout = {
    breadcrumbs: [
        { title: 'Apps', href: '/apps' },
        { title: 'New app', href: '/apps/create' },
    ],
};
