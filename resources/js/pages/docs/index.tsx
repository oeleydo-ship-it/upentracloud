import { Head, Link } from '@inertiajs/react';
import {
    Activity,
    ArrowLeft,
    ArrowRight,
    BookOpen,
    Code2,
    CreditCard,
    Database,
    Globe,
    HardDrive,
    Rocket,
    Search,
    Server,
    Sparkles,
    Store,
    Users,
} from 'lucide-react';
import type { ComponentType } from 'react';
import { useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

type DocPage = {
    id: string;
    title: string;
    shortTitle: string;
    summary: string;
    icon: ComponentType<{ className?: string }>;
    steps: { heading: string; body: string; code?: string }[];
    tips?: string[];
};

const DOC_PAGES: DocPage[] = [
    {
        id: 'getting-started',
        title: 'Welcome & Quick Start',
        shortTitle: 'Quick Start',
        summary:
            'Set up your workspace, launch your first server, and get your first website or application live in minutes.',
        icon: Server,
        steps: [
            {
                heading: '1. Organize Your Projects',
                body: 'Use the Projects switcher in the sidebar to create a workspace for each client, brand, or environment. Your servers, apps, databases, domains, and billing stay neatly organized per project.',
            },
            {
                heading: '2. Launch or Connect a Server',
                body: 'Open Servers → Create Server. Pick a ready-to-use cloud server size and region, connect your own DigitalOcean, Hetzner, or Contabo account, or attach any existing Ubuntu 24.04 server with a single install command.',
            },
            {
                heading: '3. Automatic Server Setup',
                body: 'Your server is provisioned automatically with Docker, Nginx, PHP runtimes, firewall protection, and live health monitoring. As soon as the status turns Ready, you can deploy apps and databases.',
            },
        ],
        tips: [
            'You can star frequently used servers or apps so they stay pinned under Favorites in the left sidebar.',
        ],
    },
    {
        id: 'deploying-apps',
        title: 'Deploying Your Applications',
        shortTitle: 'Deploy Apps',
        summary:
            'Deploy Laravel, Node.js, PHP, static sites, or Docker projects directly from GitHub or any Git repository with zero-downtime releases.',
        icon: Rocket,
        steps: [
            {
                heading: '1. Create an Application',
                body: 'Go to App Platform → Create Application. Select your Ready server, connect your GitHub repository and branch (or paste any Git URL), and choose your framework or leave it on Auto-detect.',
            },
            {
                heading: '2. Add Environment Variables',
                body: 'Open the Environment tab to configure your APP_KEY, database credentials, mail settings, and third-party API keys. Secret values are encrypted and injected automatically on every deployment.',
            },
            {
                heading: '3. Deploy & Roll Back Anytime',
                body: 'Click Deploy Now—or simply push to your Git branch for automatic deployments. Watch live stage logs from Cloning through Testing, and roll back to any earlier release with one click if needed.',
            },
            {
                heading: '4. Faster Builds with Build Boost',
                body: 'Running a heavy frontend or Composer build on a small server? Turn on Build Boost in your app settings to offload compilation to a temporary high-memory build machine.',
            },
        ],
        tips: [
            'For Laravel apps, use the Auto-Database button on the app page to create and link a database automatically.',
            'Point your Health Check Path (in Settings) to a lightweight route like / or /up for quick, reliable release checks.',
        ],
    },
    {
        id: 'live-uptime',
        title: 'Live Uptime Monitoring',
        shortTitle: 'Live Uptime',
        summary:
            'Know the moment your website goes down with automated 5-minute availability checks and instant on-demand live probes.',
        icon: Activity,
        steps: [
            {
                heading: 'Automated 5-Minute Checks',
                body: 'Every verified domain on your live applications is checked automatically every 5 minutes on its Health Check Path. Any response below HTTP 500 counts as Up, while 5xx errors or timeouts trigger an alert after two failed checks in a row.',
            },
            {
                heading: 'Run a Real-Time "Check Live Now" Probe',
                body: 'Click "Check Live Now" inside the Uptime card on your app page to test your live website immediately. You will see the exact URL, protocol, resolved IP address, HTTP status code, and response time in milliseconds—and any resolved outage clears right away.',
            },
            {
                heading: 'Diagnosing Downtime or 502 Errors',
                body: 'If your site reports Down, inspect your container status under Runtime & Containers, check recent errors in Runtime Logs, and verify DNS and SSL status under the Domains tab.',
            },
        ],
    },
    {
        id: 'ai-assistant',
        title: 'AI Deployment Assistant',
        shortTitle: 'AI Assistant',
        summary:
            'Built-in AI troubleshooting that detects deployment errors, explains the root cause, and walks you through how to deploy.',
        icon: Sparkles,
        steps: [
            {
                heading: 'One-Click Error Detection',
                body: 'Whenever a deployment fails—or whenever you want a readiness check—click "Detect Error & Fix" in the AI Deployment Assistant card on your app page. It inspects your framework, domain status, environment keys, and build logs to identify what went wrong.',
            },
            {
                heading: 'Step-by-Step Fix & Deployment Guide',
                body: 'Get clear, numbered instructions and copy-ready commands tailored to your exact stack and error message so you can fix issues and redeploy quickly.',
            },
            {
                heading: 'Ask Anything About Deploying Your App',
                body: 'Use the quick prompts or ask follow-up questions in the chat box—such as how to configure queue workers, fix build memory errors, or set up environment variables.',
            },
        ],
        tips: [
            'Your secret environment variable values are never shared with the AI—only variable key names are used for context.',
        ],
    },
    {
        id: 'domains-ssl',
        title: 'Domains & Free SSL Certificates',
        shortTitle: 'Domains & SSL',
        summary:
            'Preview immediately with an automatic subdomain, then connect your own custom domain with automated HTTPS.',
        icon: Globe,
        steps: [
            {
                heading: 'Automatic Preview Subdomain',
                body: 'Every new application receives a ready-to-use subdomain so you can preview and share your site right after your first deployment.',
            },
            {
                heading: 'Connect Your Custom Domain',
                body: 'Open the Domains tab on your app, enter your domain name, and create a DNS A record pointing to your server’s public IPv4 address. Click Verify once DNS has propagated.',
            },
            {
                heading: 'Enable HTTPS & Force SSL',
                body: 'Click Issue SSL to generate and renew your HTTPS certificate automatically. Enable Force HTTPS to redirect all HTTP visitors to secure HTTPS.',
            },
        ],
    },
    {
        id: 'databases-backups',
        title: 'Databases, Backups & Operations',
        shortTitle: 'Databases & Backups',
        summary:
            'Manage MySQL and PostgreSQL databases, schedule off-site backups, and control cron jobs, workers, logs, and console access.',
        icon: Database,
        steps: [
            {
                heading: 'Create & Connect Databases',
                body: 'Provision MySQL or PostgreSQL databases from Databases or your server page. Click Connect App to automatically inject the host, database name, username, and password into your app’s environment.',
            },
            {
                heading: 'Automated Backups & Snapshots',
                body: 'Open Backups & Snapshots to connect S3-compatible storage, schedule daily or hourly database backups, or take on-demand server snapshots with one-click restore.',
            },
            {
                heading: 'Cron Jobs, Workers, Logs & Console',
                body: 'Schedule recurring tasks in the app Cron tab, manage queue workers on the Processes page, stream live output in Runtime Logs, and run commands directly in the built-in Console.',
            },
        ],
    },
    {
        id: 'marketplace',
        title: '1-Click Marketplace & WordPress Security',
        shortTitle: 'Marketplace',
        summary:
            'Launch popular apps like WordPress, WooCommerce, n8n, and Ghost in one click with built-in WordPress security scanning.',
        icon: Store,
        steps: [
            {
                heading: 'Install Apps in One Click',
                body: 'Open Marketplace, pick an app, choose your server, and click Install. Containers, databases, and initial admin login credentials are set up for you automatically.',
            },
            {
                heading: 'WordPress Security Scanner',
                body: 'Your WordPress and WooCommerce sites include a Security tab that continuously checks installed plugins, themes, and WordPress core versions so you can patch vulnerabilities early.',
            },
        ],
    },
    {
        id: 'teams-billing',
        title: 'Team Collaboration, Billing & Costs',
        shortTitle: 'Teams & Billing',
        summary:
            'Invite teammates with granular roles, track monthly infrastructure costs, and manage your subscription.',
        icon: Users,
        steps: [
            {
                heading: 'Invite Team Members & Set Roles',
                body: 'Open Team Settings to invite teammates by email, assign roles (Owner, Admin, Developer, Viewer), and optionally restrict access to specific apps or require Two-Factor Authentication.',
            },
            {
                heading: 'Track Costs & Invoices',
                body: 'Visit Costs to see your real-time server and usage breakdown, and open Billing to manage your plan, payment methods, and downloadable invoices.',
            },
        ],
        tips: [
            'Enable Audit Logs and IP Restrictions in Team Settings for extra workspace security.',
        ],
    },
    {
        id: 'rest-api',
        title: 'REST API & Automation',
        shortTitle: 'REST API',
        summary:
            'Automate deployments, manage servers, and connect CI/CD pipelines using personal access tokens.',
        icon: Code2,
        steps: [
            {
                heading: 'Generate an API Token',
                body: 'Go to Profile Settings → API Tokens to create a token scoped to the exact permissions you need (read, write, or deploy).',
            },
            {
                heading: 'Send Authenticated Requests',
                body: 'Pass your token in the Authorization header as a Bearer token.',
                code: 'curl -H "Authorization: Bearer YOUR_TOKEN" https://app.upentra.com/api/v1/apps',
            },
            {
                heading: 'Browse All Endpoints',
                body: 'Open the interactive API Reference to view every available endpoint, parameter, and response format.',
            },
        ],
    },
];

function initialPageId(): string {
    if (typeof window === 'undefined') {
        return DOC_PAGES[0].id;
    }
    const param = new URLSearchParams(window.location.search).get('page');
    return DOC_PAGES.some((p) => p.id === param)
        ? (param as string)
        : DOC_PAGES[0].id;
}

export default function PlatformDocs({
    appName = 'Upentra Cloud',
}: {
    appName?: string;
}) {
    const [activeId, setActiveId] = useState<string>(() => initialPageId());
    const [query, setQuery] = useState('');

    const selectPage = (id: string) => {
        setActiveId(id);
        setQuery('');
        if (typeof window !== 'undefined') {
            const url = new URL(window.location.href);
            url.searchParams.set('page', id);
            url.hash = '';
            window.history.replaceState(window.history.state, '', url);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    };

    const filteredPages = useMemo(() => {
        const needle = query.trim().toLowerCase();
        if (!needle) return DOC_PAGES;
        return DOC_PAGES.filter(
            (p) =>
                p.title.toLowerCase().includes(needle) ||
                p.summary.toLowerCase().includes(needle) ||
                p.steps.some(
                    (st) =>
                        st.heading.toLowerCase().includes(needle) ||
                        st.body.toLowerCase().includes(needle),
                ),
        );
    }, [query]);

    const currentIndex = DOC_PAGES.findIndex((p) => p.id === activeId);
    const activePage = DOC_PAGES[currentIndex] ?? DOC_PAGES[0];
    const prevPage = currentIndex > 0 ? DOC_PAGES[currentIndex - 1] : null;
    const nextPage =
        currentIndex >= 0 && currentIndex < DOC_PAGES.length - 1
            ? DOC_PAGES[currentIndex + 1]
            : null;

    return (
        <>
            <Head title={`${activePage.shortTitle} · Documentation`} />
            <div className="flex w-full flex-1 flex-col gap-6 p-6 lg:p-8">
                {/* Header */}
                <div className="flex flex-wrap items-center justify-between gap-4 border-b pb-5">
                    <div>
                        <div className="inline-flex items-center gap-2 rounded-full bg-primary/10 px-3 py-1 text-sm font-medium text-primary">
                            <BookOpen className="size-4" />
                            User Guide
                        </div>
                        <h1 className="mt-2.5 text-3xl font-bold tracking-tight lg:text-4xl">
                            {appName} Documentation
                        </h1>
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                        <div className="relative w-72 sm:w-80">
                            <Search className="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                type="search"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder="Search topics…"
                                className="h-10 pl-10 text-base"
                            />
                        </div>
                        <Button
                            variant="outline"
                            asChild
                            className="h-10 text-sm"
                        >
                            <Link href="/docs/api">
                                <Code2 className="mr-2 size-4" />
                                API Reference
                            </Link>
                        </Button>
                    </div>
                </div>

                {/* Main 2-column layout: left sidebar + individual active page */}
                <div className="grid flex-1 gap-8 lg:grid-cols-[290px_1fr]">
                    {/* Left navigation */}
                    <aside className="flex flex-col gap-6">
                        <nav
                            aria-label="Documentation pages"
                            className="space-y-1"
                        >
                            <p className="px-3 pb-2 text-xs font-semibold tracking-wider uppercase text-muted-foreground">
                                Guides
                            </p>
                            {filteredPages.length === 0 ? (
                                <p className="px-3 py-2 text-sm text-muted-foreground">
                                    No topics match “{query}”.
                                </p>
                            ) : (
                                filteredPages.map((page) => {
                                    const active = page.id === activePage.id;
                                    return (
                                        <button
                                            key={page.id}
                                            type="button"
                                            onClick={() => selectPage(page.id)}
                                            aria-current={
                                                active ? 'page' : undefined
                                            }
                                            className={cn(
                                                'flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-left text-base transition-colors',
                                                active
                                                    ? 'bg-primary/10 font-semibold text-primary'
                                                    : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                                            )}
                                        >
                                            <page.icon className="size-4.5 shrink-0" />
                                            <span className="truncate">
                                                {page.shortTitle}
                                            </span>
                                        </button>
                                    );
                                })
                            )}
                        </nav>

                        <div className="border-t pt-5">
                            <p className="px-3 pb-2 text-xs font-semibold tracking-wider uppercase text-muted-foreground">
                                Quick Actions
                            </p>
                            <div className="space-y-1">
                                <Link
                                    href="/servers/create"
                                    className="flex items-center gap-3 rounded-lg px-3 py-2 text-base text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                >
                                    <HardDrive className="size-4.5 shrink-0" />
                                    Add a Server
                                </Link>
                                <Link
                                    href="/apps/create"
                                    className="flex items-center gap-3 rounded-lg px-3 py-2 text-base text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                >
                                    <Rocket className="size-4.5 shrink-0" />
                                    Deploy an App
                                </Link>
                                <Link
                                    href="/billing"
                                    className="flex items-center gap-3 rounded-lg px-3 py-2 text-base text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                >
                                    <CreditCard className="size-4.5 shrink-0" />
                                    Billing &amp; Plans
                                </Link>
                            </div>
                        </div>
                    </aside>

                    {/* Active individual page */}
                    <article className="flex flex-col justify-between rounded-xl border bg-card p-8 shadow-2xs lg:p-10">
                        <div>
                            <div className="flex items-start gap-4 border-b pb-6">
                                <div className="flex size-12 shrink-0 items-center justify-center rounded-xl border bg-primary/10 text-primary">
                                    <activePage.icon className="size-6" />
                                </div>
                                <div>
                                    <p className="text-sm font-medium text-muted-foreground">
                                        Page {currentIndex + 1} of{' '}
                                        {DOC_PAGES.length}
                                    </p>
                                    <h2 className="mt-0.5 text-2xl font-bold tracking-tight lg:text-3xl">
                                        {activePage.title}
                                    </h2>
                                    <p className="mt-2 text-base leading-relaxed text-muted-foreground lg:text-lg">
                                        {activePage.summary}
                                    </p>
                                </div>
                            </div>

                            <div className="mt-8 space-y-7">
                                {activePage.steps.map((step) => (
                                    <div key={step.heading}>
                                        <h3 className="text-lg font-semibold text-foreground lg:text-xl">
                                            {step.heading}
                                        </h3>
                                        <p className="mt-2 text-base leading-7 text-muted-foreground lg:text-[17px]">
                                            {step.body}
                                        </p>
                                        {step.code ? (
                                            <pre className="mt-3 overflow-x-auto rounded-lg border bg-muted/40 p-4 font-mono text-sm text-foreground">
                                                {step.code}
                                            </pre>
                                        ) : null}
                                    </div>
                                ))}
                            </div>

                            {activePage.tips && activePage.tips.length > 0 ? (
                                <div className="mt-8 rounded-xl border bg-muted/25 p-5">
                                    <p className="text-sm font-semibold tracking-wide uppercase text-foreground">
                                        Helpful Tips
                                    </p>
                                    <ul className="mt-2 list-disc space-y-1.5 pl-5 text-base leading-relaxed text-muted-foreground">
                                        {activePage.tips.map((tip) => (
                                            <li key={tip}>{tip}</li>
                                        ))}
                                    </ul>
                                </div>
                            ) : null}

                            {activePage.id === 'rest-api' ? (
                                <div className="mt-8 flex flex-wrap gap-3">
                                    <Button asChild>
                                        <Link href="/docs/api">
                                            Open API Reference
                                        </Link>
                                    </Button>
                                    <Button variant="outline" asChild>
                                        <Link href="/settings/api-tokens">
                                            Manage API Tokens
                                        </Link>
                                    </Button>
                                </div>
                            ) : null}
                        </div>

                        {/* Previous / Next page navigation */}
                        <div className="mt-10 flex flex-wrap items-center justify-between gap-4 border-t pt-6">
                            {prevPage ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => selectPage(prevPage.id)}
                                    className="h-11 gap-2 px-4 text-base"
                                >
                                    <ArrowLeft className="size-4" />
                                    <span>{prevPage.shortTitle}</span>
                                </Button>
                            ) : (
                                <div />
                            )}

                            {nextPage ? (
                                <Button
                                    type="button"
                                    onClick={() => selectPage(nextPage.id)}
                                    className="h-11 gap-2 px-4 text-base"
                                >
                                    <span>Next: {nextPage.shortTitle}</span>
                                    <ArrowRight className="size-4" />
                                </Button>
                            ) : null}
                        </div>
                    </article>
                </div>
            </div>
        </>
    );
}
