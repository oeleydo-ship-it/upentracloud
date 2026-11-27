import { Head, Link, router, useForm } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type EventOption = { value: string; label: string };
type MemberSettings = { name: string; email: string; events: string[] };
type WebhookChannel = {
    ulid: string;
    type: string;
    label: string;
    events: string[];
};

export default function TeamNotifications({
    team,
    events,
    mine,
    members,
    webhooks = [],
    canManage = false,
}: {
    team: { ulid: string; name: string };
    events: EventOption[];
    mine: string[];
    members: MemberSettings[] | null;
    webhooks?: WebhookChannel[];
    canManage?: boolean;
}) {
    const form = useForm({ events: mine });
    const [channelType, setChannelType] = useState<'slack' | 'discord' | 'telegram'>('slack');
    const webhookForm = useForm({
        type: 'slack' as 'slack' | 'discord' | 'telegram',
        label: '',
        webhook_url: '',
        bot_token: '',
        chat_id: '',
        events: events.map((e) => e.value),
    });

    const addWebhook = (e: FormEvent) => {
        e.preventDefault();
        webhookForm.post(`/teams/${team.ulid}/notifications/webhooks`, {
            preserveScroll: true,
            onSuccess: () => webhookForm.reset('label', 'webhook_url', 'bot_token', 'chat_id'),
        });
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put(`/teams/${team.ulid}/notifications`, { preserveScroll: true });
    };

    return (
        <>
            <Head title="Email notifications" />
            <div className="flex flex-1 flex-col gap-8 p-6 lg:p-8">
                <div>
                    <Link
                        href={`/teams/${team.ulid}/settings`}
                        className="text-sm text-muted-foreground hover:underline"
                    >
                        {team.name}
                    </Link>
                    <h1 className="mt-1 text-3xl font-semibold tracking-tight">
                        Email notifications
                    </h1>
                    <p className="mt-1 max-w-2xl text-muted-foreground">
                        Choose what this team emails you about. Emails go to the
                        address on your account and never include secrets or
                        logs.
                    </p>
                </div>

                <form onSubmit={save} className="flex max-w-xl flex-col gap-4">
                    <fieldset className="flex flex-col gap-3 rounded-lg border bg-card p-5">
                        <legend className="px-1 text-sm font-medium">
                            Email me when
                        </legend>
                        {events.map((option) => (
                            <label
                                key={option.value}
                                className="flex items-center gap-3"
                            >
                                <Checkbox
                                    checked={form.data.events.includes(
                                        option.value,
                                    )}
                                    onCheckedChange={(on) =>
                                        form.setData(
                                            'events',
                                            on === true
                                                ? [
                                                      ...form.data.events,
                                                      option.value,
                                                  ]
                                                : form.data.events.filter(
                                                      (e) => e !== option.value,
                                                  ),
                                        )
                                    }
                                />
                                <span>{option.label}</span>
                            </label>
                        ))}
                    </fieldset>
                    <div>
                        <Button disabled={form.processing || !form.isDirty}>
                            Save
                        </Button>
                    </div>
                </form>

                {members ? (
                    <section
                        aria-labelledby="everyone"
                        className="flex max-w-3xl flex-col gap-3"
                    >
                        <h2 id="everyone" className="text-base font-semibold">
                            What each member gets
                        </h2>
                        <ul className="divide-y rounded-lg border bg-card">
                            {members.map((member) => (
                                <li
                                    key={member.email}
                                    className="flex flex-col gap-1 px-4 py-3"
                                >
                                    <span className="font-medium">
                                        {member.name}{' '}
                                        <span className="text-sm font-normal text-muted-foreground">
                                            {member.email}
                                        </span>
                                    </span>
                                    <span className="text-sm text-muted-foreground">
                                        {member.events.length === 0
                                            ? 'Nothing'
                                            : events
                                                  .filter((e) =>
                                                      member.events.includes(
                                                          e.value,
                                                      ),
                                                  )
                                                  .map((e) => e.label)
                                                  .join(', ')}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : null}

                {canManage ? (
                    <section
                        aria-labelledby="webhook-channels"
                        className="flex max-w-3xl flex-col gap-4"
                    >
                        <div>
                            <h2
                                id="webhook-channels"
                                className="text-base font-semibold"
                            >
                                Slack, Discord &amp; Telegram channels
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                Send team alerts to chat channels.
                            </p>
                        </div>

                        <form
                            onSubmit={addWebhook}
                            className="grid gap-3 rounded-lg border bg-card p-5 sm:grid-cols-2"
                        >
                            <div className="space-y-1">
                                <Label htmlFor="channel_type">Channel</Label>
                                <select
                                    id="channel_type"
                                    className="flex h-9 w-full rounded-md border bg-background px-3 text-sm"
                                    value={channelType}
                                    onChange={(e) => {
                                        const val = e.target.value as
                                            | 'slack'
                                            | 'discord'
                                            | 'telegram';
                                        setChannelType(val);
                                        webhookForm.setData('type', val);
                                    }}
                                >
                                    <option value="slack">Slack</option>
                                    <option value="discord">Discord</option>
                                    <option value="telegram">Telegram</option>
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="channel_label">
                                    Label (optional)
                                </Label>
                                <Input
                                    id="channel_label"
                                    value={webhookForm.data.label}
                                    onChange={(e) =>
                                        webhookForm.setData(
                                            'label',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="#ops-alerts"
                                />
                            </div>

                            {channelType === 'telegram' ? (
                                <>
                                    <div className="space-y-1">
                                        <Label htmlFor="bot_token">
                                            Bot token
                                        </Label>
                                        <Input
                                            id="bot_token"
                                            value={webhookForm.data.bot_token}
                                            onChange={(e) =>
                                                webhookForm.setData(
                                                    'bot_token',
                                                    e.target.value,
                                                )
                                            }
                                            required
                                        />
                                        <InputError
                                            message={
                                                webhookForm.errors.bot_token
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="chat_id">Chat ID</Label>
                                        <Input
                                            id="chat_id"
                                            value={webhookForm.data.chat_id}
                                            onChange={(e) =>
                                                webhookForm.setData(
                                                    'chat_id',
                                                    e.target.value,
                                                )
                                            }
                                            required
                                        />
                                        <InputError
                                            message={webhookForm.errors.chat_id}
                                        />
                                    </div>
                                </>
                            ) : (
                                <div className="space-y-1 sm:col-span-2">
                                    <Label htmlFor="webhook_url">
                                        Webhook URL
                                    </Label>
                                    <Input
                                        id="webhook_url"
                                        type="url"
                                        value={webhookForm.data.webhook_url}
                                        onChange={(e) =>
                                            webhookForm.setData(
                                                'webhook_url',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="https://hooks.slack.com/services/..."
                                        required
                                    />
                                    <InputError
                                        message={webhookForm.errors.webhook_url}
                                    />
                                </div>
                            )}

                            <div className="sm:col-span-2">
                                <Button
                                    type="submit"
                                    disabled={webhookForm.processing}
                                >
                                    Add channel
                                </Button>
                            </div>
                        </form>

                        {webhooks.length > 0 && (
                            <ul className="divide-y rounded-lg border bg-card">
                                {webhooks.map((w) => (
                                    <li
                                        key={w.ulid}
                                        className="flex items-center justify-between px-4 py-3 text-sm"
                                    >
                                        <div>
                                            <span className="font-medium">
                                                {w.label}
                                            </span>
                                            <span className="ml-2 rounded bg-muted px-1.5 py-0.5 font-mono text-xs uppercase text-muted-foreground">
                                                {w.type}
                                            </span>
                                        </div>
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                router.delete(
                                                    `/teams/${team.ulid}/notifications/webhooks/${w.ulid}`,
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Remove
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                ) : null}
            </div>
        </>
    );
}
