import { Form, Head, Link, useForm, usePage } from "@inertiajs/react";
import { Check, Copy, CreditCard, Eye, EyeOff } from "lucide-react";
import { type FormEvent, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
    AiSettingsPanel,
    type AiSettings,
} from "@/components/upentra/ai-settings";
import {
    BuildBoostSettingsPanel,
    type BuildBoostSettings,
} from "@/components/upentra/build-boost-settings";
import {
    CloudflareSettingsPanel,
    type CloudflareSettings,
} from "@/components/upentra/cloudflare-settings";
import {
    WordfenceSettingsPanel,
    type WordfenceSettings,
} from "@/components/upentra/wordfence-settings";
import {
    GitHubSettingsPanel,
    type GitHubSettings,
} from "@/components/upentra/github-settings";
import { FaviconSettingsPanel } from "@/components/upentra/favicon-settings";
import { LogoSettingsPanel } from "@/components/upentra/logo-settings";
import { BrandThemePicker } from "@/components/upentra/brand-theme-picker";
import type { BrandPreset, BrandTheme } from "@/lib/brand-theme";
import {
    ProviderOAuthSettingsPanel,
    type ProviderOAuthSettings,
} from "@/components/upentra/provider-oauth-settings";
import { cn } from "@/lib/utils";
import type { ServerModes } from "@/types";

type TabKey =
    | "general"
    | "features"
    | "managed"
    | "billing"
    | "cloudflare"
    | "wordfence"
    | "github"
    | "providers"
    | "build-boost"
    | "ai";

function initialTab(available: TabKey[]): TabKey {
    if (typeof window === "undefined") {
        return available[0];
    }
    const raw = new URLSearchParams(window.location.search).get("tab");

    return available.includes(raw as TabKey) ? (raw as TabKey) : available[0];
}

type SettingsProps = ServerModes & {
    waf: boolean;
    email_verification: boolean;
};

type ManagedReadiness = {
    providerAccounts: number;
    hasGlobalMarkup: boolean;
    catalogSizes: number;
};

type BillingSettings = {
    require_payment_for_managed: boolean;
    stripe_key: string;
    has_stripe_secret: boolean;
    stripe_secret_preview: string;
    has_webhook_secret: boolean;
    webhook_secret_preview: string;
    stripe_metered_price_id: string;
    stripe_meter_event: string;
    billing_threshold_cents: number;
    billing_grace_days: number;
    billing_delete_after_days: number;
    webhook_url: string;
};

const switches: {
    name: "managed" | "own_provider" | "byo" | "waf" | "email_verification";
    prop: keyof SettingsProps;
    label: string;
    description: string;
}[] = [
    {
        name: "managed",
        prop: "managed",
        label: "Managed servers",
        description:
            "Customers create servers in the platform’s provider accounts and pay provider price plus markup.",
    },
    {
        name: "own_provider",
        prop: "ownProvider",
        label: "Own provider account",
        description:
            "Customers connect their own DigitalOcean (OAuth or token) or Hetzner token and pay the provider directly.",
    },
    {
        name: "byo",
        prop: "byo",
        label: "Bring your own server",
        description:
            "Customers connect any Ubuntu 24.04 server by IP with a one-time install command.",
    },
    {
        name: "waf",
        prop: "waf",
        label: "Web Application Firewall (WAF)",
        description:
            "Block common SQLi/XSS/traversal patterns and known scanner user-agents across web and API routes.",
    },
    {
        name: "email_verification",
        prop: "email_verification",
        label: "Require email verification",
        description:
            "Require new accounts to verify their email address before accessing the dashboard. Off by default in local dev.",
    },
];

export default function AdminSettings({
    settings,
    managedReadiness,
    billing,
    providerOAuth,
    general,
    cloudflare,
    wordfence,
    github,
    buildBoost,
    ai,
}: {
    github?: GitHubSettings;
    buildBoost?: BuildBoostSettings;
    ai?: AiSettings;
    general?: {
        app_name: string;
        favicon_url: string | null;
        logo_url?: string | null;
        theme?: BrandTheme | null;
        default_theme?: BrandTheme;
        theme_presets?: BrandPreset[];
    };
    cloudflare?: CloudflareSettings;
    wordfence?: WordfenceSettings;
    settings: SettingsProps;
    managedReadiness?: ManagedReadiness;
    billing?: BillingSettings;
    providerOAuth?: ProviderOAuthSettings;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [showSecret, setShowSecret] = useState(false);
    const [showWebhookSecret, setShowWebhookSecret] = useState(false);
    const [copiedWebhook, setCopiedWebhook] = useState(false);

    // One tab per section; a section the server didn't send has no tab.
    const tabs = (
        [
            { key: "general", label: "General", shown: !!general },
            { key: "features", label: "Features", shown: true },
            {
                key: "managed",
                label: "Managed servers",
                shown: !!managedReadiness,
            },
            { key: "billing", label: "Billing", shown: !!billing },
            { key: "cloudflare", label: "Cloudflare", shown: !!cloudflare },
            { key: "wordfence", label: "WordPress security", shown: !!wordfence },
            { key: "github", label: "GitHub", shown: !!github },
            {
                key: "providers",
                label: "Provider sign-in",
                shown: !!providerOAuth,
            },
            { key: "build-boost", label: "Build boost", shown: !!buildBoost },
            { key: "ai", label: "AI Assistant", shown: !!ai },
        ] as { key: TabKey; label: string; shown: boolean }[]
    ).filter((t) => t.shown);
    const [tab, setTab] = useState<TabKey>(() =>
        initialTab(tabs.map((t) => t.key)),
    );
    // Kept in the URL so a save (which redirects back) lands on the same tab.
    const changeTab = (next: TabKey) => {
        setTab(next);
        const url = new URL(window.location.href);
        url.searchParams.set("tab", next);
        window.history.replaceState(window.history.state, "", url);
    };

    const billingForm = useForm({
        require_payment_for_managed:
            billing?.require_payment_for_managed ?? true,
        stripe_key: billing?.stripe_key ?? "",
        stripe_secret: "",
        stripe_webhook_secret: "",
        stripe_metered_price_id: billing?.stripe_metered_price_id ?? "",
        stripe_meter_event:
            billing?.stripe_meter_event ?? "upentra_managed_usage",
        billing_threshold_cents: billing?.billing_threshold_cents ?? 10000,
        billing_grace_days: billing?.billing_grace_days ?? 7,
        billing_delete_after_days: billing?.billing_delete_after_days ?? 14,
    });

    const saveBilling = (event: FormEvent) => {
        event.preventDefault();
        billingForm.put("/admin/settings/billing", {
            preserveScroll: true,
            onSuccess: () => {
                billingForm.setData((prev) => ({
                    ...prev,
                    stripe_secret: "",
                    stripe_webhook_secret: "",
                }));
            },
        });
    };

    const copyWebhook = () => {
        if (!billing?.webhook_url) return;
        navigator.clipboard?.writeText(billing.webhook_url);
        setCopiedWebhook(true);
        setTimeout(() => setCopiedWebhook(false), 1800);
    };

    return (
        <>
            <Head title="Platform settings" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Platform settings
                    </h1>
                    <p className="mt-1 max-w-prose text-muted-foreground">
                        Settings that apply to every team on the platform.
                    </p>
                </div>

                <div
                    role="tablist"
                    aria-label="Settings sections"
                    className="flex gap-1 overflow-x-auto overflow-y-hidden border-b"
                >
                    {tabs.map((t) => (
                        <button
                            key={t.key}
                            id={`tab-${t.key}`}
                            type="button"
                            role="tab"
                            aria-selected={tab === t.key}
                            aria-controls={`panel-${t.key}`}
                            onClick={() => changeTab(t.key)}
                            className={cn(
                                "-mb-px border-b-2 px-3.5 py-2.5 text-sm whitespace-nowrap transition-colors",
                                tab === t.key
                                    ? "border-primary font-semibold text-primary"
                                    : "border-transparent text-muted-foreground hover:text-foreground",
                            )}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>

                <div
                    role="tabpanel"
                    id={`panel-${tab}`}
                    aria-labelledby={`tab-${tab}`}
                    className="flex flex-col gap-6"
                >
                    {tab === "general" && general ? (
                        <>
                            <Form
                                action="/admin/settings/general"
                                method="put"
                                options={{ preserveScroll: true }}
                                className="flex max-w-2xl flex-col gap-3 rounded-lg border bg-card p-5"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <Label htmlFor="app_name">
                                            App name
                                        </Label>
                                        <Input
                                            id="app_name"
                                            name="app_name"
                                            required
                                            maxLength={60}
                                            defaultValue={general.app_name}
                                        />
                                        <p className="text-sm text-muted-foreground">
                                            Shown in page titles and emails. Set
                                            during setup; overrides APP_NAME.
                                        </p>
                                        {errors.app_name ? (
                                            <p className="text-sm text-destructive">
                                                {errors.app_name}
                                            </p>
                                        ) : null}
                                        <div>
                                            <Button disabled={processing}>
                                                Save name
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                            <LogoSettingsPanel
                                logoUrl={general.logo_url ?? null}
                            />
                            <FaviconSettingsPanel
                                faviconUrl={general.favicon_url ?? null}
                            />
                            {general.default_theme && general.theme_presets ? (
                                <div className="flex max-w-2xl flex-col gap-3 rounded-lg border bg-card p-5">
                                    <div>
                                        <h2 className="text-base font-semibold">
                                            Default colours
                                        </h2>
                                        <p className="mt-1 text-sm text-muted-foreground">
                                            The panel's sidebar and primary
                                            colours for everyone. Users can
                                            pick their own in Settings &gt;
                                            Appearance, which overrides this
                                            for them.
                                        </p>
                                    </div>
                                    <BrandThemePicker
                                        presets={general.theme_presets}
                                        value={general.theme ?? null}
                                        fallback={general.default_theme}
                                        fallbackLabel="Teal"
                                        action="/admin/settings/theme"
                                    />
                                </div>
                            ) : null}
                        </>
                    ) : null}

                    {tab === "features" ? (
                        <>
                            <p className="max-w-2xl text-sm text-muted-foreground">
                                Choose which ways customers can add servers and
                                which protections are on. Turning a way off
                                hides it for new servers; existing servers keep
                                running.
                            </p>
                            <Form
                                action="/admin/settings"
                                method="put"
                                options={{ preserveScroll: true }}
                                transform={(data) => ({
                                    managed: data.managed === "1",
                                    own_provider: data.own_provider === "1",
                                    byo: data.byo === "1",
                                    waf: data.waf === "1",
                                    email_verification:
                                        data.email_verification === "1",
                                })}
                                className="flex max-w-2xl flex-col gap-6"
                            >
                                {({ processing }) => (
                                    <>
                                        <fieldset className="divide-y rounded-lg border bg-card">
                                            <legend className="sr-only">
                                                Ways to add servers
                                            </legend>
                                            {switches.map((item) => (
                                                <label
                                                    key={item.name}
                                                    className="flex cursor-pointer items-start gap-4 p-5"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        name={item.name}
                                                        value="1"
                                                        defaultChecked={
                                                            settings[item.prop]
                                                        }
                                                        className="mt-1 size-4 accent-[var(--signal)]"
                                                    />
                                                    <span className="grid gap-1">
                                                        <span className="font-medium">
                                                            {item.label}
                                                        </span>
                                                        <span className="text-muted-foreground">
                                                            {item.description}
                                                        </span>
                                                    </span>
                                                </label>
                                            ))}
                                        </fieldset>
                                        <div>
                                            <Button disabled={processing}>
                                                Save settings
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        </>
                    ) : null}

                    {tab === "managed" && managedReadiness ? (
                        <section
                            aria-labelledby="managed-readiness"
                            className="max-w-2xl rounded-lg border bg-card p-5"
                        >
                            <h2
                                id="managed-readiness"
                                className="text-base font-semibold"
                            >
                                Managed servers configuration
                            </h2>
                            <ul className="mt-3 space-y-2 text-sm text-muted-foreground">
                                <li>
                                    Platform provider accounts:{" "}
                                    <span className="font-medium text-foreground">
                                        {managedReadiness.providerAccounts}
                                    </span>{" "}
                                    (
                                    <Link
                                        href="/admin/providers"
                                        className="underline"
                                    >
                                        Manage tokens &amp; defaults
                                    </Link>
                                    )
                                </li>
                                <li>
                                    Synced catalog sizes:{" "}
                                    <span className="font-medium text-foreground">
                                        {managedReadiness.catalogSizes}
                                    </span>
                                </li>
                                <li>
                                    Global markup rule:{" "}
                                    <span className="font-medium text-foreground">
                                        {managedReadiness.hasGlobalMarkup
                                            ? "Configured"
                                            : "Missing"}
                                    </span>{" "}
                                    (
                                    <Link
                                        href="/admin/markup"
                                        className="underline"
                                    >
                                        Configure markup
                                    </Link>
                                    )
                                </li>
                            </ul>
                        </section>
                    ) : null}

                    {tab === "billing" && billing ? (
                        <section
                            aria-labelledby="payment-config"
                            className="max-w-2xl rounded-lg border bg-card p-5"
                        >
                            <div className="flex items-start justify-between gap-3 border-b pb-4">
                                <div className="flex items-start gap-3">
                                    <div className="flex size-9 shrink-0 items-center justify-center rounded-lg border bg-signal/10 text-signal">
                                        <CreditCard className="size-4" />
                                    </div>
                                    <div>
                                        <h2
                                            id="payment-config"
                                            className="text-base font-semibold"
                                        >
                                            Payment &amp; Billing Configuration
                                            (Stripe)
                                        </h2>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            Configure Stripe keys and payment
                                            gating for Managed server
                                            provisioning.
                                        </p>
                                    </div>
                                </div>
                                <span
                                    className={
                                        billing.has_stripe_secret
                                            ? "rounded-full bg-emerald-500/10 px-2.5 py-0.5 text-xs font-medium text-emerald-600"
                                            : "rounded-full bg-amber-500/10 px-2.5 py-0.5 text-xs font-medium text-amber-600"
                                    }
                                >
                                    {billing.has_stripe_secret
                                        ? "Configured"
                                        : "Not configured"}
                                </span>
                            </div>

                            <form
                                onSubmit={saveBilling}
                                className="mt-4 flex flex-col gap-4"
                            >
                                <label className="flex cursor-pointer items-start gap-3 rounded-lg border bg-muted/20 p-3.5">
                                    <input
                                        type="checkbox"
                                        checked={
                                            billingForm.data
                                                .require_payment_for_managed
                                        }
                                        onChange={(e) =>
                                            billingForm.setData(
                                                "require_payment_for_managed",
                                                e.target.checked,
                                            )
                                        }
                                        className="mt-0.5 size-4 accent-[var(--signal)]"
                                    />
                                    <span className="grid gap-0.5 text-sm">
                                        <span className="font-medium">
                                            Require payment before provisioning
                                            Managed servers
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            Customers must have an active
                                            billing subscription and payment
                                            method on file before they can
                                            create a Managed server.
                                        </span>
                                    </span>
                                </label>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="stripe_key">
                                            Stripe Publishable Key
                                        </Label>
                                        <Input
                                            id="stripe_key"
                                            value={billingForm.data.stripe_key}
                                            onChange={(e) =>
                                                billingForm.setData(
                                                    "stripe_key",
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="pk_live_... or pk_test_..."
                                        />
                                    </div>

                                    <div className="grid gap-1.5">
                                        <div className="flex items-center justify-between">
                                            <Label htmlFor="stripe_secret">
                                                Stripe Secret Key
                                            </Label>
                                            {billing.has_stripe_secret && (
                                                <span className="text-[11px] text-muted-foreground">
                                                    Saved (
                                                    {billing.stripe_secret_preview ||
                                                        "••••"}
                                                    )
                                                </span>
                                            )}
                                        </div>
                                        <div className="relative">
                                            <Input
                                                id="stripe_secret"
                                                type={
                                                    showSecret
                                                        ? "text"
                                                        : "password"
                                                }
                                                value={
                                                    billingForm.data
                                                        .stripe_secret
                                                }
                                                onChange={(e) =>
                                                    billingForm.setData(
                                                        "stripe_secret",
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder={
                                                    billing.has_stripe_secret
                                                        ? "Leave blank to keep existing"
                                                        : "sk_live_... or sk_test_..."
                                                }
                                                className="pr-9"
                                            />
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setShowSecret((v) => !v)
                                                }
                                                className="absolute right-2.5 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                                aria-label="Toggle Stripe secret visibility"
                                            >
                                                {showSecret ? (
                                                    <EyeOff className="size-4" />
                                                ) : (
                                                    <Eye className="size-4" />
                                                )}
                                            </button>
                                        </div>
                                    </div>

                                    <div className="grid gap-1.5">
                                        <div className="flex items-center justify-between">
                                            <Label htmlFor="stripe_webhook_secret">
                                                Stripe Webhook Secret
                                            </Label>
                                            {billing.has_webhook_secret && (
                                                <span className="text-[11px] text-muted-foreground">
                                                    Saved (
                                                    {billing.webhook_secret_preview ||
                                                        "••••"}
                                                    )
                                                </span>
                                            )}
                                        </div>
                                        <div className="relative">
                                            <Input
                                                id="stripe_webhook_secret"
                                                type={
                                                    showWebhookSecret
                                                        ? "text"
                                                        : "password"
                                                }
                                                value={
                                                    billingForm.data
                                                        .stripe_webhook_secret
                                                }
                                                onChange={(e) =>
                                                    billingForm.setData(
                                                        "stripe_webhook_secret",
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder={
                                                    billing.has_webhook_secret
                                                        ? "Leave blank to keep existing"
                                                        : "whsec_..."
                                                }
                                                className="pr-9"
                                            />
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setShowWebhookSecret(
                                                        (v) => !v,
                                                    )
                                                }
                                                className="absolute right-2.5 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                                aria-label="Toggle webhook secret visibility"
                                            >
                                                {showWebhookSecret ? (
                                                    <EyeOff className="size-4" />
                                                ) : (
                                                    <Eye className="size-4" />
                                                )}
                                            </button>
                                        </div>
                                    </div>

                                    <div className="grid gap-1.5">
                                        <Label htmlFor="stripe_metered_price_id">
                                            Metered Usage Price ID
                                        </Label>
                                        <Input
                                            id="stripe_metered_price_id"
                                            value={
                                                billingForm.data
                                                    .stripe_metered_price_id
                                            }
                                            onChange={(e) =>
                                                billingForm.setData(
                                                    "stripe_metered_price_id",
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="price_..."
                                        />
                                    </div>
                                </div>

                                <div className="grid gap-4 sm:grid-cols-4">
                                    <div className="grid gap-1.5 sm:col-span-1">
                                        <Label htmlFor="stripe_meter_event">
                                            Meter Event
                                        </Label>
                                        <Input
                                            id="stripe_meter_event"
                                            value={
                                                billingForm.data
                                                    .stripe_meter_event
                                            }
                                            onChange={(e) =>
                                                billingForm.setData(
                                                    "stripe_meter_event",
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="billing_threshold_cents">
                                            Threshold (cents)
                                        </Label>
                                        <Input
                                            id="billing_threshold_cents"
                                            type="number"
                                            min={100}
                                            value={
                                                billingForm.data
                                                    .billing_threshold_cents
                                            }
                                            onChange={(e) =>
                                                billingForm.setData(
                                                    "billing_threshold_cents",
                                                    Number(e.target.value),
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="billing_grace_days">
                                            Grace days
                                        </Label>
                                        <Input
                                            id="billing_grace_days"
                                            type="number"
                                            min={1}
                                            value={
                                                billingForm.data
                                                    .billing_grace_days
                                            }
                                            onChange={(e) =>
                                                billingForm.setData(
                                                    "billing_grace_days",
                                                    Number(e.target.value),
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="billing_delete_after_days">
                                            Delete after (days)
                                        </Label>
                                        <Input
                                            id="billing_delete_after_days"
                                            type="number"
                                            min={1}
                                            value={
                                                billingForm.data
                                                    .billing_delete_after_days
                                            }
                                            onChange={(e) =>
                                                billingForm.setData(
                                                    "billing_delete_after_days",
                                                    Number(e.target.value),
                                                )
                                            }
                                        />
                                    </div>
                                </div>

                                <div className="flex items-center justify-between gap-2 rounded-lg border bg-muted/20 px-3 py-2 text-xs">
                                    <div className="min-w-0">
                                        <span className="font-medium text-foreground">
                                            Stripe Webhook URL:{" "}
                                        </span>
                                        <code className="truncate font-mono text-muted-foreground">
                                            {billing.webhook_url}
                                        </code>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={copyWebhook}
                                        className="inline-flex shrink-0 items-center gap-1 rounded border bg-card px-2 py-1 text-xs font-medium hover:border-foreground/30"
                                    >
                                        {copiedWebhook ? (
                                            <>
                                                <Check className="size-3 text-emerald-600" />
                                                Copied
                                            </>
                                        ) : (
                                            <>
                                                <Copy className="size-3" />
                                                Copy
                                            </>
                                        )}
                                    </button>
                                </div>

                                <div>
                                    <Button disabled={billingForm.processing}>
                                        {billingForm.processing
                                            ? "Saving..."
                                            : "Save payment settings"}
                                    </Button>
                                </div>
                            </form>
                        </section>
                    ) : null}

                    {tab === "cloudflare" && cloudflare ? (
                        <CloudflareSettingsPanel settings={cloudflare} />
                    ) : null}

                    {tab === "wordfence" && wordfence ? (
                        <WordfenceSettingsPanel settings={wordfence} />
                    ) : null}

                    {tab === "github" && github ? (
                        <GitHubSettingsPanel settings={github} />
                    ) : null}

                    {tab === "providers" && providerOAuth ? (
                        <ProviderOAuthSettingsPanel settings={providerOAuth} />
                    ) : null}

                    {tab === "build-boost" && buildBoost ? (
                        <BuildBoostSettingsPanel
                            settings={buildBoost}
                            errors={errors}
                        />
                    ) : null}

                    {tab === "ai" && ai ? (
                        <AiSettingsPanel settings={ai} errors={errors} />
                    ) : null}
                </div>
            </div>
        </>
    );
}

AdminSettings.layout = {
    breadcrumbs: [{ title: "Platform settings", href: "/admin/settings" }],
};
