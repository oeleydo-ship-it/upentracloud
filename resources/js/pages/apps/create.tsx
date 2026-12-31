import { Head, Link, useForm } from "@inertiajs/react";
import {
    AlertCircle,
    Atom,
    Check,
    CircleCheck,
    Cog,
    Container,
    FileCode,
    GitBranch,
    Github,
    Globe,
    Hexagon,
    Link2,
    Lock,
    MapPin,
    RefreshCw,
    Rocket,
    Search,
    Server as ServerIcon,
    Sparkles,
    Triangle,
    Zap,
} from "lucide-react";
import type { LucideIcon } from "lucide-react";
import type { FormEvent, ReactNode } from "react";
import { useEffect, useMemo, useRef, useState } from "react";
import InputError from "@/components/input-error";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Skeleton } from "@/components/ui/skeleton";
import { Spinner } from "@/components/ui/spinner";
import { EmptyState } from "@/components/upentra/empty-state";
import {
    GitHubConnectionMenu,
    gitHubConnectUrl,
} from "@/components/upentra/github-connection";
import {
    PlanLimitAlert,
    type QuotaStatus,
} from "@/components/upentra/plan-limit-alert";
import { ProviderMark } from "@/components/upentra/provider-mark";
import { cn } from "@/lib/utils";
import type { Option } from "@/types/apps";

type Repository = { fullName: string; private: boolean; defaultBranch: string };
type Source = "github" | "url";
type ServerOption = {
    ulid: string;
    name: string;
    provider?: string | null;
    region?: string | null;
    size?: string | null;
    ipv4?: string | null;
    apps?: number;
    postgresInstalled?: boolean;
    canInstallPostgres?: boolean;
};

const selectClass =
    "h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30";

/** Plain glyphs in each framework's colour: no copied logo artwork. */
const TYPE_META: Record<
    string,
    { icon: LucideIcon; tile: string; hint: string }
> = {
    auto: {
        icon: Sparkles,
        tile: "bg-primary/10 text-primary",
        hint: "Read the repository on the first deploy",
    },
    laravel: {
        icon: Triangle,
        tile: "bg-[#ff2d20]/10 text-[#ff2d20]",
        hint: "PHP-FPM, Composer, migrations",
    },
    nextjs: {
        icon: Triangle,
        tile: "bg-foreground text-background",
        hint: "Node server behind the proxy",
    },
    react: {
        icon: Atom,
        tile: "bg-[#149eca]/10 text-[#149eca]",
        hint: "Built once, served as files",
    },
    node: {
        icon: Hexagon,
        tile: "bg-[#5fa04e]/10 text-[#5fa04e]",
        hint: "Long-running process on a port",
    },
    rust: {
        icon: Cog,
        tile: "bg-[#ce422b]/10 text-[#ce422b]",
        hint: "cargo build --release, or a Dockerfile",
    },
    go: {
        icon: Zap,
        tile: "bg-[#00add8]/10 text-[#00add8]",
        hint: "Go toolchain on the server, or a Dockerfile",
    },
    docker: {
        icon: Container,
        tile: "bg-[#1d63ed]/10 text-[#1d63ed]",
        hint: "Builds and runs your Dockerfile",
    },
    static: {
        icon: FileCode,
        tile: "bg-muted text-muted-foreground",
        hint: "HTML, CSS and JS served by nginx",
    },
};

/** Created on the first deploy, with its own user, and saved to the app's .env. */
const DATABASES: { value: string; label: string; hint: string }[] = [
    {
        value: "postgresql",
        label: "PostgreSQL",
        hint: "New database and user, port 5432",
    },
    {
        value: "mysql",
        label: "MySQL",
        hint: "New database and user, port 3306",
    },
];

const NAME_PATTERN = /^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/;
const URL_PATTERN = /^(https?:\/\/[^\s/]+\/\S+|git@[^\s:]+:\S+|ssh:\/\/\S+)$/;

/** A failed GitHub lookup. reconnect: only connecting GitHub again fixes it. */
class GitHubLoadError extends Error {
    constructor(
        message: string,
        public readonly reconnect: boolean,
    ) {
        super(message);
    }
}

async function getJson<T>(url: string): Promise<T> {
    let response: Response;

    try {
        response = await fetch(url, {
            headers: { Accept: "application/json" },
            credentials: "same-origin",
        });
    } catch {
        throw new GitHubLoadError(
            "Couldn't reach Upentra. Check your connection and try again.",
            false,
        );
    }

    // A proxy or crash can answer with HTML, so don't assume JSON.
    const body = (await response.json().catch(() => null)) as {
        message?: string;
        reconnect?: boolean;
    } | null;

    if (!response.ok) {
        throw new GitHubLoadError(
            body?.message ??
                `Loading from GitHub failed (HTTP ${response.status}). Try again, or reconnect GitHub.`,
            body?.reconnect ?? false,
        );
    }

    return body as T;
}

function repoHost(url: string): string | null {
    const match =
        url.match(/^https?:\/\/([^/\s]+)\//) ?? url.match(/^git@([^:\s]+):/);

    return match ? match[1] : null;
}

function repoPath(url: string): string {
    return url
        .replace(/^https?:\/\/[^/]+\//, "")
        .replace(/^git@[^:]+:/, "")
        .replace(/\.git$/, "");
}

function slugify(value: string): string {
    return value
        .toLowerCase()
        .replace(/[^a-z0-9-]+/g, "-")
        .replace(/^-+|-+$/g, "")
        .slice(0, 50);
}

function Section({
    step,
    title,
    description,
    done,
    children,
}: {
    step: number;
    title: string;
    description: string;
    done: boolean;
    children: ReactNode;
}) {
    return (
        <section className="rounded-xl border bg-card shadow-xs">
            <header className="flex items-start gap-3 border-b px-5 py-4">
                <span
                    className={cn(
                        "mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold",
                        done
                            ? "bg-primary text-primary-foreground"
                            : "border bg-background text-muted-foreground",
                    )}
                >
                    {done ? <Check className="size-3.5" /> : step}
                </span>
                <div>
                    <h2 className="font-semibold">{title}</h2>
                    <p className="text-sm text-muted-foreground">
                        {description}
                    </p>
                </div>
            </header>
            <div className="flex flex-col gap-5 p-5">{children}</div>
        </section>
    );
}

function ChoiceCard({
    selected,
    onSelect,
    children,
    className,
    label,
}: {
    selected: boolean;
    onSelect: () => void;
    children: ReactNode;
    className?: string;
    label?: string;
}) {
    return (
        <button
            type="button"
            role="radio"
            aria-checked={selected}
            aria-label={label}
            onClick={onSelect}
            className={cn(
                "relative flex w-full rounded-lg border bg-background p-3 text-left transition outline-none",
                "hover:border-primary/50 hover:bg-accent/40 focus-visible:ring-[3px] focus-visible:ring-ring/50",
                selected &&
                    "border-primary bg-primary/5 ring-1 ring-primary hover:bg-primary/5 dark:bg-primary/10",
                className,
            )}
        >
            {children}
            {selected ? (
                <CircleCheck
                    aria-hidden
                    className="absolute top-2.5 right-2.5 size-4 text-primary"
                />
            ) : null}
        </button>
    );
}

function Stepper({ current }: { current: number }) {
    const steps = ["Source", "Configure", "Deploy"];

    return (
        <ol className="flex items-center gap-2 text-sm">
            {steps.map((label, i) => {
                const n = i + 1;
                const done = n < current;
                const active = n === current;

                return (
                    <li key={label} className="flex items-center gap-2">
                        {i > 0 ? (
                            <span
                                aria-hidden
                                className={cn(
                                    "h-px w-6 sm:w-10",
                                    done || active ? "bg-primary" : "bg-border",
                                )}
                            />
                        ) : null}
                        <span
                            className={cn(
                                "flex items-center gap-1.5",
                                active
                                    ? "font-medium text-foreground"
                                    : "text-muted-foreground",
                            )}
                        >
                            <span
                                className={cn(
                                    "flex size-5 items-center justify-center rounded-full text-[11px] font-semibold",
                                    done &&
                                        "bg-primary text-primary-foreground",
                                    active &&
                                        "bg-primary/15 text-primary ring-1 ring-primary",
                                    !done && !active && "border",
                                )}
                            >
                                {done ? <Check className="size-3" /> : n}
                            </span>
                            {label}
                        </span>
                    </li>
                );
            })}
        </ol>
    );
}

function SummaryRow({
    label,
    value,
    mono,
}: {
    label: string;
    value: ReactNode;
    mono?: boolean;
}) {
    return (
        <div className="flex items-baseline justify-between gap-4 py-2 text-sm">
            <dt className="shrink-0 text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    "min-w-0 truncate text-right",
                    mono && "font-mono text-xs",
                )}
            >
                {value}
            </dd>
        </div>
    );
}

export default function CreateApp({
    servers,
    types,
    github,
    githubAvailable = true,
    quota,
}: {
    servers: ServerOption[];
    types: Option[];
    github: { username: string } | null;
    githubAvailable?: boolean;
    quota?: QuotaStatus;
}) {
    const [source, setSource] = useState<Source>(github ? "github" : "url");
    const [repositories, setRepositories] = useState<Repository[] | null>(null);
    const [branches, setBranches] = useState<string[]>([]);
    const [branchesLoading, setBranchesLoading] = useState(false);
    const [githubError, setGithubError] = useState<string | null>(null);
    const [githubReconnect, setGithubReconnect] = useState(false);
    const [query, setQuery] = useState("");
    const form = useForm({
        name: "",
        server: servers[0]?.ulid ?? "",
        type: "auto",
        database: "",
        repository_url: "",
        repository_full_name: "",
        branch: "main",
    });
    const { data, setData, errors, processing } = form;
    const billingErrors = errors as Record<string, string | undefined>;

    // Clear a field's server error as soon as the person edits it.
    const previous = useRef(data);
    useEffect(() => {
        const changed = (Object.keys(data) as (keyof typeof data)[]).filter(
            (key) => data[key] !== previous.current[key],
        );
        previous.current = data;

        if (changed.length > 0) {
            form.clearErrors(...changed);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data]);

    useEffect(() => {
        if (source !== "github" || !github || repositories !== null) {
            return;
        }

        getJson<{ repositories: Repository[] }>("/github/repositories")
            .then((body) => setRepositories(body.repositories))
            .catch((error: Error) => {
                setGithubError(error.message);
                setGithubReconnect(
                    error instanceof GitHubLoadError && error.reconnect,
                );
                setRepositories([]);
            });
    }, [source, github, repositories]);

    // After a disconnect or switch the page reloads its props: start the picker over.
    const githubUsername = github?.username ?? null;
    const shownUsername = useRef(githubUsername);
    useEffect(() => {
        if (shownUsername.current === githubUsername) {
            return;
        }

        shownUsername.current = githubUsername;
        setRepositories(null);
        setGithubError(null);
        setGithubReconnect(false);
        setData((d) => ({
            ...d,
            repository_full_name: "",
            repository_url: "",
        }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [githubUsername]);

    const retryRepositories = () => {
        setGithubError(null);
        setGithubReconnect(false);
        setRepositories(null);
    };

    const pickRepository = (fullName: string) => {
        const repo = repositories?.find((r) => r.fullName === fullName);
        setBranches([]);
        setData((d) => ({
            ...d,
            repository_full_name: fullName,
            repository_url: repo ? `git@github.com:${repo.fullName}.git` : "",
            branch: repo?.defaultBranch ?? "main",
            name: d.name || slugify(repo?.fullName.split("/")[1] ?? ""),
        }));

        if (repo) {
            setBranchesLoading(true);
            getJson<{ branches: string[] }>(
                `/github/repositories/${repo.fullName}/branches`,
            )
                .then((body) => setBranches(body.branches))
                .catch(() => setBranches([repo.defaultBranch]))
                .finally(() => setBranchesLoading(false));
        }
    };

    const filteredRepos = useMemo(() => {
        const q = query.trim().toLowerCase();

        return (repositories ?? []).filter((r) =>
            r.fullName.toLowerCase().includes(q),
        );
    }, [repositories, query]);

    const url = data.repository_url.trim();
    const urlLooksValid = URL_PATTERN.test(url);
    const nameLooksValid = data.name === "" || NAME_PATTERN.test(data.name);
    const selectedServer = servers.find((s) => s.ulid === data.server);
    const selectedType = types.find((t) => t.value === data.type);
    const choosesDatabase = data.type === "laravel" || data.type === "auto";
    const selectedDatabase = DATABASES.find((d) => d.value === data.database);
    const missingPostgres =
        data.database === "postgresql" &&
        selectedServer?.postgresInstalled === false;

    const sourceDone =
        source === "github"
            ? data.repository_full_name !== "" && data.branch !== ""
            : urlLooksValid && data.branch.trim() !== "";
    const configureDone =
        data.name !== "" &&
        nameLooksValid &&
        data.server !== "" &&
        (!choosesDatabase || data.database !== "");
    const currentStep = !sourceDone ? 1 : !configureDone ? 2 : 3;

    const switchSource = (next: Source) => {
        if (next === source) {
            return;
        }

        setSource(next);
        setData((d) => ({
            ...d,
            repository_url: "",
            repository_full_name: "",
            branch: "main",
        }));
        setBranches([]);
    };

    const suggestNameFromUrl = () => {
        if (data.name !== "" || !urlLooksValid) {
            return;
        }

        const last = repoPath(url).split("/").pop() ?? "";
        const slug = slugify(last);

        if (slug !== "") {
            setData("name", slug);
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((d) => ({
            ...d,
            repository_full_name:
                source === "github" ? d.repository_full_name : null,
            database: choosesDatabase && d.database !== "" ? d.database : null,
        }));
        form.post("/apps");
    };

    if (servers.length === 0) {
        return (
            <>
                <Head title="New app" />
                <div className="mx-auto w-full max-w-3xl p-6 lg:p-10">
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

    const sourceError =
        errors.repository_full_name ?? errors.repository_url ?? undefined;

    return (
        <>
            <Head title="New app" />
            <form
                onSubmit={submit}
                noValidate
                className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-8 p-6 lg:p-10"
            >
                <div className="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h1 className="text-3xl font-semibold tracking-tight">
                            Deploy a new app
                        </h1>
                        <p className="mt-1.5 text-muted-foreground">
                            Point Upentra at a repository. Each push to the
                            branch can deploy it.
                        </p>
                    </div>
                    <Stepper current={currentStep} />
                </div>

                <PlanLimitAlert quota={quota} />

                <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <div className="flex flex-col gap-6">
                        <Section
                            step={1}
                            title="Import source"
                            description="Where Upentra pulls your code from."
                            done={sourceDone}
                        >
                            <div
                                role="radiogroup"
                                aria-label="Where the code is"
                                className="grid gap-3 sm:grid-cols-2"
                            >
                                <ChoiceCard
                                    selected={source === "github"}
                                    onSelect={() => switchSource("github")}
                                    label="GitHub"
                                >
                                    <span className="flex items-center gap-3">
                                        <span className="flex size-10 items-center justify-center rounded-lg bg-foreground text-background">
                                            <Github className="size-5" />
                                        </span>
                                        <span>
                                            <span className="block font-medium">
                                                GitHub
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                {github
                                                    ? `Connected as @${github.username}`
                                                    : "Pick a repo, auto deploy key and webhook"}
                                            </span>
                                        </span>
                                    </span>
                                </ChoiceCard>
                                <ChoiceCard
                                    selected={source === "url"}
                                    onSelect={() => switchSource("url")}
                                    label="Git URL"
                                >
                                    <span className="flex items-center gap-3">
                                        <span className="flex size-10 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                            <Link2 className="size-5" />
                                        </span>
                                        <span>
                                            <span className="block font-medium">
                                                Git URL
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                GitLab, Bitbucket or any Git
                                                host
                                            </span>
                                        </span>
                                    </span>
                                </ChoiceCard>
                            </div>

                            {source === "github" && !github ? (
                                <div className="flex flex-col items-center gap-3 rounded-lg border border-dashed px-6 py-8 text-center">
                                    <span className="flex size-11 items-center justify-center rounded-full bg-muted">
                                        <Github className="size-5" />
                                    </span>
                                    <div>
                                        <p className="font-medium">
                                            Connect GitHub to pick a repository
                                        </p>
                                        <p className="mt-1 max-w-sm text-sm text-muted-foreground">
                                            {githubAvailable
                                                ? "Upentra adds a read-only deploy key and a push webhook to the repository you choose."
                                                : "GitHub isn't set up on this platform yet. Use a Git URL instead, or ask an administrator to add it in Admin → Settings → GitHub."}
                                        </p>
                                    </div>
                                    {githubAvailable ? (
                                        <Button asChild>
                                            <a href="/auth/github?next=/apps/create">
                                                <Github aria-hidden />
                                                Connect GitHub
                                            </a>
                                        </Button>
                                    ) : (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={() => switchSource("url")}
                                        >
                                            <Link2 aria-hidden />
                                            Use a Git URL
                                        </Button>
                                    )}
                                </div>
                            ) : null}

                            {source === "github" && github ? (
                                <div className="flex flex-col gap-4">
                                    <div className="grid gap-2">
                                        <div className="flex items-center justify-between gap-2">
                                            <Label htmlFor="repository-search">
                                                Repository
                                            </Label>
                                            <GitHubConnectionMenu
                                                username={github.username}
                                                next="/apps/create"
                                            />
                                        </div>
                                        <div className="overflow-hidden rounded-lg border">
                                            <div className="relative border-b">
                                                <Search
                                                    aria-hidden
                                                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                                />
                                                <input
                                                    id="repository-search"
                                                    value={query}
                                                    onChange={(e) =>
                                                        setQuery(e.target.value)
                                                    }
                                                    placeholder={`Search ${github.username}'s repositories…`}
                                                    autoComplete="off"
                                                    spellCheck={false}
                                                    disabled={
                                                        repositories === null
                                                    }
                                                    className="h-10 w-full bg-transparent pr-3 pl-9 text-sm outline-none placeholder:text-muted-foreground"
                                                />
                                            </div>
                                            <div
                                                id="repository"
                                                role="listbox"
                                                aria-label="Repositories"
                                                className="max-h-64 overflow-y-auto"
                                            >
                                                {repositories === null ? (
                                                    <div className="flex flex-col gap-1 p-2">
                                                        {[0, 1, 2, 3].map(
                                                            (i) => (
                                                                <div
                                                                    key={i}
                                                                    className="flex items-center gap-3 px-2 py-2"
                                                                >
                                                                    <Skeleton className="size-4 rounded-full" />
                                                                    <Skeleton className="h-4 w-48" />
                                                                    <Skeleton className="ml-auto h-4 w-14" />
                                                                </div>
                                                            ),
                                                        )}
                                                        <span className="sr-only">
                                                            Loading your
                                                            repositories…
                                                        </span>
                                                    </div>
                                                ) : filteredRepos.length ===
                                                  0 ? (
                                                    <p className="px-4 py-8 text-center text-sm text-muted-foreground">
                                                        {githubError
                                                            ? "Couldn't load your repositories."
                                                            : query
                                                              ? `No repository matches “${query}”.`
                                                              : "No repositories found on this GitHub account."}
                                                    </p>
                                                ) : (
                                                    filteredRepos.map((r) => {
                                                        const selected =
                                                            data.repository_full_name ===
                                                            r.fullName;

                                                        return (
                                                            <button
                                                                key={r.fullName}
                                                                type="button"
                                                                role="option"
                                                                aria-selected={
                                                                    selected
                                                                }
                                                                onClick={() =>
                                                                    pickRepository(
                                                                        r.fullName,
                                                                    )
                                                                }
                                                                className={cn(
                                                                    "flex w-full items-center gap-3 border-b px-4 py-2.5 text-left text-sm last:border-b-0 hover:bg-accent/60",
                                                                    selected &&
                                                                        "bg-primary/5 dark:bg-primary/10",
                                                                )}
                                                            >
                                                                <Github
                                                                    aria-hidden
                                                                    className="size-4 shrink-0 text-muted-foreground"
                                                                />
                                                                <span className="min-w-0 flex-1 truncate font-medium">
                                                                    {r.fullName}
                                                                </span>
                                                                {r.private ? (
                                                                    <Badge
                                                                        variant="outline"
                                                                        className="gap-1"
                                                                    >
                                                                        <Lock className="size-3" />
                                                                        Private
                                                                    </Badge>
                                                                ) : null}
                                                                <span className="hidden items-center gap-1 font-mono text-xs text-muted-foreground sm:flex">
                                                                    <GitBranch className="size-3" />
                                                                    {
                                                                        r.defaultBranch
                                                                    }
                                                                </span>
                                                                {selected ? (
                                                                    <Check className="size-4 text-primary" />
                                                                ) : null}
                                                            </button>
                                                        );
                                                    })
                                                )}
                                            </div>
                                        </div>
                                        {githubError ? (
                                            <div
                                                role="alert"
                                                className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2"
                                            >
                                                <p className="flex items-start gap-2 text-sm text-destructive">
                                                    <AlertCircle
                                                        aria-hidden
                                                        className="mt-0.5 size-4 shrink-0"
                                                    />
                                                    {githubError}
                                                </p>
                                                <div className="flex gap-2">
                                                    {githubReconnect ? null : (
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={
                                                                retryRepositories
                                                            }
                                                        >
                                                            Try again
                                                        </Button>
                                                    )}
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        variant={
                                                            githubReconnect
                                                                ? "default"
                                                                : "outline"
                                                        }
                                                    >
                                                        <a
                                                            href={gitHubConnectUrl(
                                                                "/apps/create",
                                                            )}
                                                        >
                                                            <RefreshCw
                                                                aria-hidden
                                                            />
                                                            Reconnect GitHub
                                                        </a>
                                                    </Button>
                                                </div>
                                            </div>
                                        ) : (
                                            <InputError message={sourceError} />
                                        )}
                                    </div>

                                    {data.repository_full_name ? (
                                        <div className="grid gap-2 sm:max-w-xs">
                                            <Label htmlFor="branch">
                                                Branch
                                            </Label>
                                            <div className="relative">
                                                <select
                                                    id="branch"
                                                    value={data.branch}
                                                    onChange={(e) =>
                                                        setData(
                                                            "branch",
                                                            e.target.value,
                                                        )
                                                    }
                                                    disabled={branchesLoading}
                                                    className={cn(
                                                        selectClass,
                                                        "font-mono",
                                                    )}
                                                >
                                                    {(branches.length > 0
                                                        ? branches
                                                        : [data.branch]
                                                    ).map((b) => (
                                                        <option
                                                            key={b}
                                                            value={b}
                                                        >
                                                            {b}
                                                        </option>
                                                    ))}
                                                </select>
                                                {branchesLoading ? (
                                                    <Spinner className="absolute top-1/2 right-8 size-4 -translate-y-1/2 text-muted-foreground" />
                                                ) : null}
                                            </div>
                                            <p className="text-xs text-muted-foreground">
                                                Pushes to this branch can
                                                trigger a deploy.
                                            </p>
                                            <InputError
                                                message={errors.branch}
                                            />
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}

                            {source === "url" ? (
                                <div className="grid gap-4 sm:grid-cols-[1fr_12rem]">
                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="repository_url">
                                            Repository URL
                                        </Label>
                                        <div className="relative">
                                            <Input
                                                id="repository_url"
                                                value={data.repository_url}
                                                onChange={(e) =>
                                                    setData(
                                                        "repository_url",
                                                        e.target.value,
                                                    )
                                                }
                                                onBlur={suggestNameFromUrl}
                                                placeholder="https://github.com/acme/shop.git"
                                                className="pr-9 font-mono text-sm"
                                                autoComplete="off"
                                                spellCheck={false}
                                                aria-invalid={
                                                    sourceError !== undefined ||
                                                    undefined
                                                }
                                            />
                                            {url !== "" ? (
                                                urlLooksValid ? (
                                                    <CircleCheck
                                                        aria-hidden
                                                        className="absolute top-1/2 right-3 size-4 -translate-y-1/2 text-emerald-600 dark:text-emerald-400"
                                                    />
                                                ) : (
                                                    <AlertCircle
                                                        aria-hidden
                                                        className="absolute top-1/2 right-3 size-4 -translate-y-1/2 text-amber-500"
                                                    />
                                                )
                                            ) : null}
                                        </div>
                                        {url !== "" && !urlLooksValid ? (
                                            <p className="text-xs text-amber-600 dark:text-amber-400">
                                                That doesn't look like a Git URL
                                                yet. Use
                                                https://host/owner/repo.git or
                                                git@host:owner/repo.git.
                                            </p>
                                        ) : (
                                            <p className="text-xs text-muted-foreground">
                                                Public repositories work as they
                                                are. For a private one, add the
                                                app's deploy key to it after
                                                creating the app.
                                            </p>
                                        )}
                                        <InputError message={sourceError} />
                                    </div>
                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="branch_url">
                                            Branch
                                        </Label>
                                        <div className="relative">
                                            <GitBranch
                                                aria-hidden
                                                className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                            />
                                            <Input
                                                id="branch_url"
                                                value={data.branch}
                                                onChange={(e) =>
                                                    setData(
                                                        "branch",
                                                        e.target.value,
                                                    )
                                                }
                                                className="pl-9 font-mono text-sm"
                                                autoComplete="off"
                                                spellCheck={false}
                                                aria-invalid={
                                                    errors.branch !==
                                                        undefined || undefined
                                                }
                                            />
                                        </div>
                                        <InputError message={errors.branch} />
                                    </div>
                                </div>
                            ) : null}
                        </Section>

                        <Section
                            step={2}
                            title="Configure"
                            description="Name the app, choose where it runs and how it's built."
                            done={configureDone}
                        >
                            <div className="grid gap-2 sm:max-w-sm">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    value={data.name}
                                    onChange={(e) =>
                                        setData(
                                            "name",
                                            e.target.value.toLowerCase(),
                                        )
                                    }
                                    placeholder="shop"
                                    autoComplete="off"
                                    spellCheck={false}
                                    className="font-mono text-sm"
                                    aria-invalid={
                                        errors.name !== undefined ||
                                        !nameLooksValid ||
                                        undefined
                                    }
                                />
                                {!nameLooksValid ? (
                                    <p className="text-xs text-amber-600 dark:text-amber-400">
                                        Use lowercase letters, numbers and
                                        dashes, starting and ending with a
                                        letter or number.
                                    </p>
                                ) : (
                                    <p className="text-xs text-muted-foreground">
                                        Lowercase letters, numbers and dashes.
                                        Used for the folder and process names.
                                    </p>
                                )}
                                <InputError message={errors.name} />
                            </div>

                            <div className="grid gap-2">
                                <Label id="server-label">Server</Label>
                                <div
                                    id="server"
                                    role="radiogroup"
                                    aria-labelledby="server-label"
                                    className="grid gap-3 sm:grid-cols-2"
                                >
                                    {servers.map((s) => {
                                        const specs = [s.size, s.region]
                                            .filter(Boolean)
                                            .join(" · ");

                                        return (
                                            <ChoiceCard
                                                key={s.ulid}
                                                selected={
                                                    data.server === s.ulid
                                                }
                                                onSelect={() =>
                                                    setData("server", s.ulid)
                                                }
                                                label={s.name}
                                            >
                                                <span className="flex min-w-0 items-center gap-3 pr-6">
                                                    {s.provider ? (
                                                        <ProviderMark
                                                            provider={
                                                                s.provider
                                                            }
                                                        />
                                                    ) : (
                                                        <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-muted text-muted-foreground">
                                                            <ServerIcon className="size-5" />
                                                        </span>
                                                    )}
                                                    <span className="min-w-0">
                                                        <span className="block truncate font-medium">
                                                            {s.name}
                                                        </span>
                                                        <span className="flex items-center gap-1 truncate text-xs text-muted-foreground">
                                                            {s.region ? (
                                                                <MapPin className="size-3 shrink-0" />
                                                            ) : null}
                                                            {specs ||
                                                                "Your own server"}
                                                        </span>
                                                        <span className="mt-0.5 flex gap-2 text-xs text-muted-foreground">
                                                            {s.ipv4 ? (
                                                                <span className="font-mono">
                                                                    {s.ipv4}
                                                                </span>
                                                            ) : null}
                                                            {s.apps !==
                                                            undefined ? (
                                                                <span>
                                                                    {s.apps}{" "}
                                                                    {s.apps ===
                                                                    1
                                                                        ? "app"
                                                                        : "apps"}
                                                                </span>
                                                            ) : null}
                                                        </span>
                                                    </span>
                                                </span>
                                            </ChoiceCard>
                                        );
                                    })}
                                </div>
                                <InputError message={errors.server} />
                            </div>

                            <div className="grid gap-2">
                                <Label id="type-label">Framework</Label>
                                <div
                                    id="type"
                                    role="radiogroup"
                                    aria-labelledby="type-label"
                                    className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"
                                >
                                    {types.map((t) => {
                                        const meta =
                                            TYPE_META[t.value] ??
                                            TYPE_META.static;
                                        const Icon = meta.icon;

                                        return (
                                            <ChoiceCard
                                                key={t.value}
                                                selected={data.type === t.value}
                                                onSelect={() =>
                                                    setData("type", t.value)
                                                }
                                                label={t.label}
                                            >
                                                <span className="flex min-w-0 items-center gap-3 pr-5">
                                                    <span
                                                        className={cn(
                                                            "flex size-9 shrink-0 items-center justify-center rounded-lg",
                                                            meta.tile,
                                                        )}
                                                    >
                                                        <Icon className="size-4" />
                                                    </span>
                                                    <span className="min-w-0">
                                                        <span className="block text-sm leading-tight font-medium">
                                                            {t.label}
                                                        </span>
                                                        <span className="mt-0.5 block text-xs leading-snug text-muted-foreground">
                                                            {meta.hint}
                                                        </span>
                                                    </span>
                                                </span>
                                            </ChoiceCard>
                                        );
                                    })}
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Not sure? Detect automatically reads the
                                    repository on the first deploy. You can
                                    change it later.
                                </p>
                                <InputError message={errors.type} />
                            </div>

                            {choosesDatabase ? (
                                <div className="grid gap-2">
                                    <Label id="database-label">Database</Label>
                                    <div
                                        id="database"
                                        role="radiogroup"
                                        aria-labelledby="database-label"
                                        className="grid gap-3 sm:grid-cols-2"
                                    >
                                        {DATABASES.map((d) => (
                                            <ChoiceCard
                                                key={d.value}
                                                selected={
                                                    data.database === d.value
                                                }
                                                onSelect={() =>
                                                    setData("database", d.value)
                                                }
                                                label={d.label}
                                            >
                                                <span className="min-w-0 pr-6">
                                                    <span className="block text-sm leading-tight font-medium">
                                                        {d.label}
                                                    </span>
                                                    <span className="mt-0.5 block text-xs leading-snug text-muted-foreground">
                                                        {d.hint}
                                                    </span>
                                                </span>
                                            </ChoiceCard>
                                        ))}
                                    </div>
                                    {missingPostgres ? (
                                        <p className="text-xs text-amber-600 dark:text-amber-400">
                                            {selectedServer?.canInstallPostgres
                                                ? `PostgreSQL isn't on ${selectedServer.name} yet. The first deploy installs it, which adds a few minutes.`
                                                : `PostgreSQL isn't on ${selectedServer?.name} yet. Ask someone who manages its databases to install it, or choose another database.`}
                                        </p>
                                    ) : (
                                        <p className="text-xs text-muted-foreground">
                                            Choose one. The first deploy creates
                                            it and saves its details to the
                                            app's .env. DB_ values you add in
                                            the Environment tab first are kept
                                            instead.
                                        </p>
                                    )}
                                    <InputError message={errors.database} />
                                </div>
                            ) : null}
                        </Section>
                    </div>

                    <aside className="flex flex-col gap-4 lg:sticky lg:top-6">
                        <section className="rounded-xl border bg-card shadow-xs">
                            <header className="flex items-center gap-3 border-b px-5 py-4">
                                <span className="flex size-8 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                    <Rocket className="size-4" />
                                </span>
                                <div>
                                    <h2 className="font-semibold">Deploy</h2>
                                    <p className="text-xs text-muted-foreground">
                                        Review, then create the app.
                                    </p>
                                </div>
                            </header>
                            <dl className="divide-y px-5 py-1">
                                <SummaryRow
                                    label="Repository"
                                    mono
                                    value={
                                        url ? (
                                            <span title={url}>
                                                {data.repository_full_name ||
                                                    repoPath(url)}
                                            </span>
                                        ) : (
                                            <span className="font-sans text-muted-foreground">
                                                Not chosen
                                            </span>
                                        )
                                    }
                                />
                                <SummaryRow
                                    label="Host"
                                    value={
                                        source === "github"
                                            ? "GitHub"
                                            : (repoHost(url) ?? "—")
                                    }
                                />
                                <SummaryRow
                                    label="Branch"
                                    mono
                                    value={data.branch || "—"}
                                />
                                <SummaryRow
                                    label="Name"
                                    mono
                                    value={
                                        data.name || (
                                            <span className="font-sans text-muted-foreground">
                                                Not set
                                            </span>
                                        )
                                    }
                                />
                                <SummaryRow
                                    label="Server"
                                    value={selectedServer?.name ?? "—"}
                                />
                                <SummaryRow
                                    label="Framework"
                                    value={selectedType?.label ?? "—"}
                                />
                                {choosesDatabase ? (
                                    <SummaryRow
                                        label="Database"
                                        value={
                                            selectedDatabase?.label ?? (
                                                <span className="font-sans text-muted-foreground">
                                                    Not chosen
                                                </span>
                                            )
                                        }
                                    />
                                ) : null}
                            </dl>
                            <div className="flex flex-col gap-3 border-t p-5">
                                <PlanLimitAlert message={billingErrors.plan} />
                                <Button
                                    type="submit"
                                    size="lg"
                                    disabled={processing}
                                    className="w-full"
                                >
                                    {processing ? (
                                        <Spinner />
                                    ) : (
                                        <Rocket aria-hidden />
                                    )}
                                    {processing ? "Creating…" : "Create app"}
                                </Button>
                                <p className="text-center text-xs text-muted-foreground">
                                    Nothing deploys yet. You can add environment
                                    variables and domains first.
                                </p>
                            </div>
                        </section>

                        <div className="flex gap-3 rounded-xl border border-dashed p-4 text-xs text-muted-foreground">
                            <Globe className="size-4 shrink-0" />
                            <p>
                                Add a custom domain, or use a free address, from
                                the app's Domains tab once it exists.
                            </p>
                        </div>
                    </aside>
                </div>
            </form>
        </>
    );
}

CreateApp.layout = {
    breadcrumbs: [
        { title: "Apps", href: "/apps" },
        { title: "New app", href: "/apps/create" },
    ],
};
