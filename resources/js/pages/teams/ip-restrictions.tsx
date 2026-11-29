import { Form, Head, Link, router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState } from '@/components/upentra/empty-state';
import { PlanLimitAlert } from '@/components/upentra/plan-limit-alert';

type IpRule = {
    ulid: string;
    ipOrCidr: string;
    label: string | null;
    createdAt: string;
};

export default function IpRestrictions({
    team,
    rules,
    currentIp,
    available,
    upgradeMessage,
}: {
    team: { ulid: string; name: string };
    rules: IpRule[];
    currentIp: string | null;
    /** The plan allows adding rules. Existing rules are enforced either way. */
    available: boolean;
    upgradeMessage: string | null;
}) {
    const base = `/teams/${team.ulid}`;

    const remove = (rule: IpRule) => {
        if (confirm(`Remove ${rule.ipOrCidr} from the allowlist?`)) {
            router.delete(`${base}/ip-restrictions/${rule.ulid}`, {
                preserveScroll: true,
            });
        }
    };

    return (
        <>
            <Head title={`${team.name} · IP allowlist`} />
            <div className="flex flex-1 flex-col gap-8 p-6 lg:p-8">
                <div>
                    <Link
                        href={`${base}/settings`}
                        className="text-sm text-muted-foreground hover:text-foreground hover:underline"
                    >
                        ← Back to team settings
                    </Link>
                    <h1 className="mt-2 text-3xl font-semibold tracking-tight">
                        IP allowlist
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Restrict dashboard and API access for {team.name} to
                        specific IP addresses or CIDR ranges. Leave empty to
                        allow all IPs.
                    </p>
                    {currentIp && (
                        <p className="mt-2 text-xs text-muted-foreground">
                            Your current IP:{' '}
                            <code className="rounded bg-muted px-1.5 py-0.5 font-mono text-foreground">
                                {currentIp}
                            </code>
                        </p>
                    )}
                </div>

                {!available ? (
                    <PlanLimitAlert
                        className="max-w-2xl"
                        message={
                            rules.length > 0
                                ? `${upgradeMessage} The rules below are still enforced, and you can remove them.`
                                : upgradeMessage
                        }
                    />
                ) : null}

                <Form
                    action={`${base}/ip-restrictions`}
                    method="post"
                    className="flex max-w-2xl flex-wrap items-end gap-3 rounded-lg border bg-card p-5"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="min-w-[200px] flex-1 space-y-1.5">
                                <Label htmlFor="ip_or_cidr">
                                    IP address or CIDR
                                </Label>
                                <Input
                                    id="ip_or_cidr"
                                    name="ip_or_cidr"
                                    placeholder={currentIp ?? '203.0.113.10/32'}
                                    required
                                />
                                <InputError message={errors.ip_or_cidr} />
                            </div>
                            <div className="min-w-[160px] flex-1 space-y-1.5">
                                <Label htmlFor="label">Label (optional)</Label>
                                <Input
                                    id="label"
                                    name="label"
                                    placeholder="Office VPN"
                                />
                                <InputError message={errors.label} />
                            </div>
                            <Button
                                type="submit"
                                disabled={processing || !available}
                            >
                                Add IP
                            </Button>
                            {errors.plan ? (
                                <PlanLimitAlert
                                    className="basis-full"
                                    message={errors.plan}
                                />
                            ) : null}
                        </>
                    )}
                </Form>

                {rules.length === 0 ? (
                    <EmptyState
                        title="No IP restrictions configured"
                        description="All IP addresses are currently allowed to access this team's dashboard and API."
                    />
                ) : (
                    <div className="max-w-3xl overflow-x-auto rounded-lg border bg-card">
                        <table className="w-full text-sm">
                            <thead className="text-left text-xs text-muted-foreground">
                                <tr className="border-b">
                                    <th className="px-4 py-2 font-medium">
                                        IP / CIDR
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Label
                                    </th>
                                    <th className="px-4 py-2 font-medium">
                                        Added
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium">
                                        Action
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {rules.map((rule) => (
                                    <tr key={rule.ulid}>
                                        <td className="px-4 py-2 font-mono font-medium">
                                            {rule.ipOrCidr}
                                        </td>
                                        <td className="px-4 py-2 text-muted-foreground">
                                            {rule.label ?? '—'}
                                        </td>
                                        <td className="px-4 py-2 text-xs text-muted-foreground">
                                            {new Date(
                                                rule.createdAt,
                                            ).toLocaleDateString()}
                                        </td>
                                        <td className="px-4 py-2 text-right">
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => remove(rule)}
                                                aria-label={`Remove ${rule.ipOrCidr}`}
                                            >
                                                <Trash2 className="size-4 text-destructive" />
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}
