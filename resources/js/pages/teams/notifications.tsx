import { Head, router, useForm } from '@inertiajs/react';
import {
    Bell,
    CheckCircle2,
    Hash,
    type LucideIcon,
    Mail,
    MessageCircle,
    PauseCircle,
    Rocket,
    Send,
    Smartphone,
    VolumeX,
    Server,
    ServerOff,
    ShieldCheck,
    Trash2,
    Users,
    XCircle,
} from 'lucide-react';
import { type FormEvent, type ReactNode, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { TeamSettingsTabs } from '@/components/upentra/team-settings-tabs';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';

type EventOption = { value: string; label: string };
type MemberSettings = { name: string; email: string; events: string[] };
type WebhookChannel = {
    ulid: string;
    type: string;
    label: string;
    detail?: string | null;
    events: string[];
};
type ChannelType = 'slack' | 'discord' | 'telegram' | 'sms';
type MuteServer = { ulid: string; name: string; muted: boolean };

const CHANNELS: { type: ChannelType; name: string; icon: LucideIcon }[] = [
    { type: 'slack', name: 'Slack', icon: Hash },
    { type: 'discord', name: 'Discord', icon: MessageCircle },
    { type: 'telegram', name: 'Telegram', icon: Send },
    { type: 'sms', name: 'SMS (Twilio)', icon: Smartphone },
];

/** An icon for an event, guessed from its label. */
function eventIcon(label: string): LucideIcon {
    const l = label.toLowerCase();
    if (l.includes('deploy') && l.includes('fail')) return XCircle;
    if (l.includes('deploy')) return Rocket;
    if (l.includes('offline')) return ServerOff;
    if (l.includes('suspend')) return PauseCircle;
    if (l.includes('online')) return CheckCircle2;
    if (l.includes('server')) return Server;
    if (l.includes('certificate')) return ShieldCheck;
    return Bell;
}

function Switch({
    checked,
    onChange,
    labelledBy,
}: {
    checked: boolean;
    onChange: (on: boolean) => void;
    labelledBy: string;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-labelledby={labelledBy}
            onClick={() => onChange(!checked)}
            className={cn(
                'relative inline-flex h-5 w-9 shrink-0 cursor-pointer items-center rounded-full transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none',
                checked ? 'bg-primary' : 'bg-input',
            )}
        >
            <span
                className={cn(
                    'inline-block size-4 rounded-full bg-white shadow transition-transform',
                    checked ? 'translate-x-4.5' : 'translate-x-0.5',
                )}
            />
        </button>
    );
}

/** A settings block: heading and description on the left, content on the right. */
function Section({
    id,
    icon: Icon,
    title,
    description,
    children,
}: {
    id: string;
    icon: LucideIcon;
    title: string;
    description: string;
    children: ReactNode;
}) {
    return (
        <section
            aria-labelledby={id}
            className="grid gap-4 border-t pt-8 lg:grid-cols-[280px_1fr] lg:gap-10"
        >
            <div>
                <div className="flex items-center gap-2">
                    <Icon className="size-4 text-muted-foreground" />
                    <h2 id={id} className="text-base font-semibold">
                        {title}
                    </h2>
                </div>
                <p className="mt-1 text-sm text-muted-foreground">
                    {description}
                </p>
            </div>
            <div className="min-w-0">{children}</div>
        </section>
    );
}

export default function TeamNotifications({
    team,
    events,
    mine,
    members,
    webhooks = [],
    canManage = false,
    servers = [],
}: {
    team: { ulid: string; name: string };
    events: EventOption[];
    mine: string[];
    members: MemberSettings[] | null;
    webhooks?: WebhookChannel[];
    canManage?: boolean;
    servers?: MuteServer[];
}) {
    const getInitials = useInitials();
    const form = useForm({ events: mine });
    const [channelType, setChannelType] = useState<ChannelType>('slack');
    const webhookForm = useForm({
        type: 'slack' as ChannelType,
        label: '',
        webhook_url: '',
        bot_token: '',
        chat_id: '',
        account_sid: '',
        auth_token: '',
        from: '',
        to: '',
        events: events.map((e) => e.value),
    });

    const setMuted = (server: MuteServer, muted: boolean) =>
        router.post(
            `/teams/${team.ulid}/notifications/mutes`,
            { server: server.ulid, muted },
            { preserveScroll: true },
        );

    const addWebhook = (e: FormEvent) => {
        e.preventDefault();
        webhookForm.post(`/teams/${team.ulid}/notifications/webhooks`, {
            preserveScroll: true,
            onSuccess: () =>
                webhookForm.reset(
                    'label',
                    'webhook_url',
                    'bot_token',
                    'chat_id',
                    'account_sid',
                    'auth_token',
                    'from',
                    'to',
                ),
        });
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put(`/teams/${team.ulid}/notifications`, { preserveScroll: true });
    };

    const toggle = (value: string, on: boolean) =>
        form.setData(
            'events',
            on
                ? [...form.data.events, value]
                : form.data.events.filter((e) => e !== value),
        );

    const allOn = events.every((e) => form.data.events.includes(e.value));

    return (
        <>
            <Head title="Notifications" />
            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-8 p-6 lg:p-8">
                <TeamSettingsTabs team={team} active="notifications" />
                <p className="-mt-2 max-w-2xl text-sm text-muted-foreground">
                    Choose what this team tells you about, by email and in chat.
                    Notifications never include secrets or logs.
                </p>

                <Section
                    id="email"
                    icon={Mail}
                    title="Email"
                    description="Sent to the address on your account. These choices are yours alone; each member picks their own."
                >
                    <form
                        onSubmit={save}
                        className="overflow-hidden rounded-xl border bg-card"
                    >
                        <div className="flex items-center justify-between gap-3 border-b px-5 py-3">
                            <span className="text-sm font-medium">
                                Email me when
                            </span>
                            <button
                                type="button"
                                className="text-xs font-medium text-primary hover:underline"
                                onClick={() =>
                                    form.setData(
                                        'events',
                                        allOn ? [] : events.map((e) => e.value),
                                    )
                                }
                            >
                                {allOn ? 'Turn all off' : 'Turn all on'}
                            </button>
                        </div>
                        <ul className="divide-y">
                            {events.map((option) => {
                                const Icon = eventIcon(option.label);
                                const id = `event-${option.value}`;
                                const on = form.data.events.includes(
                                    option.value,
                                );

                                return (
                                    <li
                                        key={option.value}
                                        className="flex items-center gap-3 px-5 py-3.5"
                                    >
                                        <span
                                            className={cn(
                                                'flex size-8 shrink-0 items-center justify-center rounded-lg',
                                                on
                                                    ? 'bg-primary/10 text-primary'
                                                    : 'bg-muted text-muted-foreground',
                                            )}
                                        >
                                            <Icon className="size-4" />
                                        </span>
                                        <span
                                            id={id}
                                            className="flex-1 text-sm"
                                        >
                                            {option.label}
                                        </span>
                                        <Switch
                                            checked={on}
                                            onChange={(v) =>
                                                toggle(option.value, v)
                                            }
                                            labelledBy={id}
                                        />
                                    </li>
                                );
                            })}
                        </ul>
                        <div className="flex items-center justify-end gap-3 border-t bg-muted/40 px-5 py-3">
                            {form.isDirty ? (
                                <span className="text-xs text-muted-foreground">
                                    Unsaved changes
                                </span>
                            ) : form.recentlySuccessful ? (
                                <span className="text-xs text-muted-foreground">
                                    Saved
                                </span>
                            ) : null}
                            <Button
                                size="sm"
                                disabled={form.processing || !form.isDirty}
                            >
                                Save
                            </Button>
                        </div>
                    </form>
                </Section>

                {members ? (
                    <Section
                        id="everyone"
                        icon={Users}
                        title="What each member gets"
                        description="A read-only view of every member's email choices."
                    >
                        <ul className="divide-y overflow-hidden rounded-xl border bg-card">
                            {members.map((member) => {
                                const theirs = events.filter((e) =>
                                    member.events.includes(e.value),
                                );

                                return (
                                    <li
                                        key={member.email}
                                        className="flex gap-3 px-5 py-4"
                                    >
                                        <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-semibold">
                                            {getInitials(member.name)}
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="text-sm font-medium">
                                                {member.name}{' '}
                                                <span className="font-normal text-muted-foreground">
                                                    {member.email}
                                                </span>
                                            </p>
                                            {theirs.length === 0 ? (
                                                <p className="mt-1 text-sm text-muted-foreground">
                                                    Nothing
                                                </p>
                                            ) : (
                                                <ul className="mt-2 flex flex-wrap gap-1.5">
                                                    {theirs.map((e) => (
                                                        <li
                                                            key={e.value}
                                                            className="rounded-full border bg-background px-2 py-0.5 text-xs text-muted-foreground"
                                                        >
                                                            {e.label}
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    </Section>
                ) : null}

                {servers.length > 0 ? (
                    <Section
                        id="mutes"
                        icon={VolumeX}
                        title="Mute servers"
                        description="A muted server sends you no email and no in-app notices. Team channels (Slack, SMS…) are not affected."
                    >
                        <ul className="divide-y rounded-xl border bg-card">
                            {servers.map((server) => (
                                <li
                                    key={server.ulid}
                                    className="flex items-center justify-between gap-3 px-5 py-3"
                                >
                                    <span className="text-sm font-medium">
                                        {server.name}
                                    </span>
                                    <label className="flex items-center gap-2 text-xs text-muted-foreground">
                                        <input
                                            type="checkbox"
                                            checked={server.muted}
                                            onChange={(e) =>
                                                setMuted(
                                                    server,
                                                    e.target.checked,
                                                )
                                            }
                                        />
                                        Muted for me
                                    </label>
                                </li>
                            ))}
                        </ul>
                    </Section>
                ) : null}

                {canManage ? (
                    <Section
                        id="webhook-channels"
                        icon={MessageCircle}
                        title="Chat channels"
                        description="Send team alerts to Slack, Discord or Telegram."
                    >
                        <div className="flex flex-col gap-4">
                            {webhooks.length > 0 ? (
                                <ul className="divide-y overflow-hidden rounded-xl border bg-card">
                                    {webhooks.map((w) => {
                                        const Icon =
                                            CHANNELS.find(
                                                (c) => c.type === w.type,
                                            )?.icon ?? Bell;

                                        return (
                                            <li
                                                key={w.ulid}
                                                className="flex items-center gap-3 px-5 py-3"
                                            >
                                                <span className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-muted">
                                                    <Icon className="size-4" />
                                                </span>
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-medium">
                                                        {w.label}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {w.type === 'sms'
                                                            ? `SMS${w.detail ? ` to ${w.detail}` : ''}`
                                                            : w.type
                                                                  .charAt(0)
                                                                  .toUpperCase() +
                                                              w.type.slice(1)}
                                                    </p>
                                                </div>
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    className="text-muted-foreground hover:text-halt"
                                                    onClick={() =>
                                                        router.delete(
                                                            `/teams/${team.ulid}/notifications/webhooks/${w.ulid}`,
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    <Trash2 className="size-4" />
                                                    Remove
                                                </Button>
                                            </li>
                                        );
                                    })}
                                </ul>
                            ) : (
                                <p className="rounded-xl border border-dashed px-5 py-4 text-sm text-muted-foreground">
                                    No chat channels yet.
                                </p>
                            )}

                            <form
                                onSubmit={addWebhook}
                                className="flex flex-col gap-4 rounded-xl border bg-card p-5"
                            >
                                <div className="flex flex-col gap-2">
                                    <span
                                        id="channel_type"
                                        className="text-sm font-medium"
                                    >
                                        Add a channel
                                    </span>
                                    <div
                                        role="radiogroup"
                                        aria-labelledby="channel_type"
                                        className="grid grid-cols-3 gap-2"
                                    >
                                        {CHANNELS.map((c) => (
                                            <button
                                                key={c.type}
                                                type="button"
                                                role="radio"
                                                aria-checked={
                                                    channelType === c.type
                                                }
                                                onClick={() => {
                                                    setChannelType(c.type);
                                                    webhookForm.setData(
                                                        'type',
                                                        c.type,
                                                    );
                                                }}
                                                className={cn(
                                                    'flex items-center justify-center gap-2 rounded-lg border px-3 py-2 text-sm font-medium transition-colors',
                                                    channelType === c.type
                                                        ? 'border-primary bg-primary/5 text-primary'
                                                        : 'hover:bg-muted',
                                                )}
                                            >
                                                <c.icon className="size-4" />
                                                {c.name}
                                            </button>
                                        ))}
                                    </div>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="space-y-1 sm:col-span-2">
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

                                    {channelType === 'sms' ? (
                                        <>
                                            {(
                                                [
                                                    [
                                                        'account_sid',
                                                        'Twilio Account SID',
                                                        'AC…',
                                                        'text',
                                                    ],
                                                    [
                                                        'auth_token',
                                                        'Twilio Auth Token',
                                                        '',
                                                        'password',
                                                    ],
                                                    [
                                                        'from',
                                                        'From (Twilio number)',
                                                        '+15551234567',
                                                        'tel',
                                                    ],
                                                    [
                                                        'to',
                                                        'To (your phone)',
                                                        '+971501234567',
                                                        'tel',
                                                    ],
                                                ] as const
                                            ).map(
                                                ([
                                                    field,
                                                    label,
                                                    placeholder,
                                                    type,
                                                ]) => (
                                                    <div
                                                        key={field}
                                                        className="space-y-1"
                                                    >
                                                        <Label htmlFor={field}>
                                                            {label}
                                                        </Label>
                                                        <Input
                                                            id={field}
                                                            type={type}
                                                            value={
                                                                webhookForm
                                                                    .data[field]
                                                            }
                                                            onChange={(e) =>
                                                                webhookForm.setData(
                                                                    field,
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder={
                                                                placeholder
                                                            }
                                                            autoComplete="off"
                                                            required
                                                        />
                                                        <InputError
                                                            message={
                                                                webhookForm
                                                                    .errors[
                                                                    field
                                                                ]
                                                            }
                                                        />
                                                    </div>
                                                ),
                                            )}
                                            <p className="text-xs text-muted-foreground sm:col-span-2">
                                                Texts cost money per message:
                                                pick only critical events below.
                                                Numbers use the international
                                                format (+country code). The
                                                token is stored encrypted.
                                            </p>
                                        </>
                                    ) : channelType === 'telegram' ? (
                                        <>
                                            <div className="space-y-1">
                                                <Label htmlFor="bot_token">
                                                    Bot token
                                                </Label>
                                                <Input
                                                    id="bot_token"
                                                    value={
                                                        webhookForm.data
                                                            .bot_token
                                                    }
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
                                                        webhookForm.errors
                                                            .bot_token
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="chat_id">
                                                    Chat ID
                                                </Label>
                                                <Input
                                                    id="chat_id"
                                                    value={
                                                        webhookForm.data.chat_id
                                                    }
                                                    onChange={(e) =>
                                                        webhookForm.setData(
                                                            'chat_id',
                                                            e.target.value,
                                                        )
                                                    }
                                                    required
                                                />
                                                <InputError
                                                    message={
                                                        webhookForm.errors
                                                            .chat_id
                                                    }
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
                                                value={
                                                    webhookForm.data.webhook_url
                                                }
                                                onChange={(e) =>
                                                    webhookForm.setData(
                                                        'webhook_url',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder={
                                                    channelType === 'discord'
                                                        ? 'https://discord.com/api/webhooks/...'
                                                        : 'https://hooks.slack.com/services/...'
                                                }
                                                required
                                            />
                                            <InputError
                                                message={
                                                    webhookForm.errors
                                                        .webhook_url
                                                }
                                            />
                                        </div>
                                    )}
                                </div>

                                <div className="flex justify-end">
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={webhookForm.processing}
                                    >
                                        Add channel
                                    </Button>
                                </div>
                            </form>
                        </div>
                    </Section>
                ) : null}
            </div>
        </>
    );
}
