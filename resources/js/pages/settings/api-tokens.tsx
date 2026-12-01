import { Form, Head, router, usePage } from "@inertiajs/react";
import { Check, Copy } from "lucide-react";
import Heading from "@/components/heading";
import InputError from "@/components/input-error";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { PlanLimitAlert } from "@/components/upentra/plan-limit-alert";
import type { QuotaStatus } from "@/components/upentra/plan-limit-alert";
import { useClipboard } from "@/hooks/use-clipboard";

type Token = {
    id: number;
    name: string;
    team: string | null;
    abilities: string[];
    lastUsedAt: string | null;
    expiresAt: string | null;
    createdAt: string | null;
};

const SELECT =
    "h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none";

function expiryLabel(days: number): string {
    return days === 365 ? "1 year" : `${days} days`;
}

function formatExpiry(value: string | null): string {
    if (!value) {
        return "Never";
    }

    const date = new Date(value);

    return date.getTime() < Date.now()
        ? `Expired ${date.toLocaleDateString()}`
        : date.toLocaleDateString();
}

const abilityHelp: Record<string, string> = {
    read: "See servers, apps and deployments",
    write: "Create and change resources",
    deploy: "Start deployments and rollbacks",
};

function formatDate(value: string | null): string {
    return value ? new Date(value).toLocaleDateString() : "Never";
}

export default function ApiTokens({
    tokens,
    availableAbilities,
    expiryOptions,
    defaultExpiryDays,
    tokenTeam,
    apiAccess,
    apiUpgradeMessage,
    quota,
}: {
    tokens: Token[];
    availableAbilities: string[];
    expiryOptions: number[];
    defaultExpiryDays: number;
    tokenTeam: string | null;
    /** The current team's plan allows new tokens. Existing tokens keep working. */
    apiAccess: boolean;
    apiUpgradeMessage: string;
    quota: QuotaStatus | null;
}) {
    const plainToken = (usePage().flash as { plainToken?: string } | undefined)
        ?.plainToken;
    const [copiedText, copy] = useClipboard();

    return (
        <>
            <Head title="API tokens" />
            <h1 className="sr-only">API tokens</h1>

            <div className="space-y-8">
                <Heading
                    variant="small"
                    title="API tokens"
                    description="Tokens let scripts and CI use the Upentra API as you. They can never do more than your role on a team allows."
                />

                {plainToken ? (
                    <div
                        role="status"
                        className="space-y-2 rounded-lg border border-live/40 bg-live/5 p-4"
                    >
                        <p className="font-medium">
                            Copy your new token now. You won't see it again.
                        </p>
                        <div className="flex items-center gap-2">
                            <code className="min-w-0 flex-1 truncate rounded-md border bg-card px-3 py-2 text-xs">
                                {plainToken}
                            </code>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => copy(plainToken)}
                            >
                                {copiedText === plainToken ? (
                                    <Check className="size-4" />
                                ) : (
                                    <Copy className="size-4" />
                                )}
                                {copiedText === plainToken ? "Copied" : "Copy"}
                            </Button>
                        </div>
                    </div>
                ) : null}

                {!apiAccess ? (
                    <PlanLimitAlert message={apiUpgradeMessage} />
                ) : (
                    <PlanLimitAlert quota={quota} />
                )}

                <Form
                    action="/settings/api-tokens"
                    method="post"
                    resetOnSuccess
                    options={{ preserveScroll: true }}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="token-name">Token name</Label>
                                <Input
                                    id="token-name"
                                    name="name"
                                    required
                                    maxLength={80}
                                    placeholder="GitHub Actions"
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="token-expiry">Expires</Label>
                                <select
                                    id="token-expiry"
                                    name="expires_in_days"
                                    defaultValue={String(defaultExpiryDays)}
                                    className={`${SELECT} max-w-xs`}
                                >
                                    {expiryOptions.map((days) => (
                                        <option key={days} value={days}>
                                            {expiryLabel(days)}
                                        </option>
                                    ))}
                                    <option value="">Never</option>
                                </select>
                                <InputError message={errors.expires_in_days} />
                            </div>
                            {tokenTeam ? (
                                <p className="text-sm text-muted-foreground">
                                    This token will only work on{" "}
                                    <span className="font-medium text-foreground">
                                        {tokenTeam}
                                    </span>
                                    . Switch team first to make a token for
                                    another one.
                                </p>
                            ) : null}
                            <fieldset className="grid gap-2">
                                <legend className="mb-1 text-sm font-medium">
                                    Permissions
                                </legend>
                                {availableAbilities.map((ability) => (
                                    <label
                                        key={ability}
                                        className="flex items-center gap-3"
                                    >
                                        <input
                                            type="checkbox"
                                            name="abilities[]"
                                            value={ability}
                                            defaultChecked={ability === "read"}
                                            className="size-4 accent-[var(--signal)]"
                                        />
                                        <span className="capitalize">
                                            {ability}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {abilityHelp[ability]}
                                        </span>
                                    </label>
                                ))}
                                <InputError message={errors.abilities} />
                            </fieldset>
                            <PlanLimitAlert message={errors.plan} />
                            <Button
                                disabled={
                                    processing ||
                                    !apiAccess ||
                                    quota?.reached === true
                                }
                            >
                                Create token
                            </Button>
                        </>
                    )}
                </Form>

                <section
                    aria-labelledby="existing-tokens"
                    className="space-y-3"
                >
                    <h2 id="existing-tokens" className="text-base font-medium">
                        Your tokens
                    </h2>
                    {tokens.length === 0 ? (
                        <p className="text-muted-foreground">
                            No tokens yet. Create one above to use the API.
                        </p>
                    ) : (
                        <table className="w-full border-y text-left text-sm">
                            <thead className="text-muted-foreground">
                                <tr className="border-b">
                                    <th className="py-2 font-medium">Name</th>
                                    <th className="py-2 font-medium">Team</th>
                                    <th className="py-2 font-medium">
                                        Permissions
                                    </th>
                                    <th className="py-2 font-medium">
                                        Last used
                                    </th>
                                    <th className="py-2 font-medium">
                                        Expires
                                    </th>
                                    <th className="py-2">
                                        <span className="sr-only">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {tokens.map((token) => (
                                    <tr
                                        key={token.id}
                                        className="border-b last:border-0"
                                    >
                                        <td className="py-2.5">{token.name}</td>
                                        <td className="py-2.5 text-muted-foreground">
                                            {token.team ?? (
                                                <span className="text-destructive">
                                                    None: revoke and create a
                                                    new token
                                                </span>
                                            )}
                                        </td>
                                        <td className="py-2.5 text-muted-foreground">
                                            {token.abilities.join(", ")}
                                        </td>
                                        <td className="py-2.5 text-muted-foreground">
                                            {formatDate(token.lastUsedAt)}
                                        </td>
                                        <td className="py-2.5 text-muted-foreground">
                                            {formatExpiry(token.expiresAt)}
                                        </td>
                                        <td className="py-2.5 text-right">
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                className="text-destructive"
                                                onClick={() => {
                                                    if (
                                                        confirm(
                                                            `Revoke “${token.name}”? Anything using it will stop working.`,
                                                        )
                                                    ) {
                                                        router.delete(
                                                            `/settings/api-tokens/${token.id}`,
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        );
                                                    }
                                                }}
                                            >
                                                Revoke
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </section>
            </div>
        </>
    );
}
