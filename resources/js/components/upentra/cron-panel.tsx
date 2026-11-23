import { router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { OutOfSync } from '@/components/upentra/out-of-sync';
import { describeCron } from '@/lib/cron';
import type { CronJobRow } from '@/types/operate';

const PRESET_LABELS: Record<string, string> = {
    every_minute: 'Every minute',
    hourly: 'Hourly',
    daily: 'Daily at 00:00',
    weekly: 'Weekly',
    monthly: 'Monthly',
};

export function CronPanel({
    serverUlid,
    jobs,
    presets,
    laravelApps,
    outOfSync,
    canManage,
}: {
    serverUlid: string;
    jobs: CronJobRow[];
    presets: Record<string, string>;
    laravelApps: { ulid: string; name: string; hasScheduler?: boolean }[];
    outOfSync: boolean;
    canManage: boolean;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const form = useForm({
        expression: '* * * * *',
        command: '',
        description: '',
    });
    const base = `/servers/${serverUlid}/cron-jobs`;
    const preview = describeCron(form.data.expression);

    const add = (event: FormEvent) => {
        event.preventDefault();
        form.post(base, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <div className="flex max-w-4xl flex-col gap-6">
            {outOfSync ? (
                <OutOfSync
                    what="cron jobs"
                    canRetry={canManage}
                    onRetry={() =>
                        router.post(
                            `${base}/sync`,
                            {},
                            { preserveScroll: true },
                        )
                    }
                />
            ) : null}

            {jobs.length === 0 ? (
                <p className="text-muted-foreground">
                    No cron jobs yet. They run as the upentra user.
                </p>
            ) : (
                <ul className="divide-y rounded-lg border bg-card">
                    {jobs.map((job) => (
                        <li
                            key={job.ulid}
                            className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3"
                        >
                            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                                <code className="truncate font-mono text-sm">
                                    {job.command}
                                </code>
                                <span className="text-xs text-muted-foreground">
                                    <span className="font-mono">
                                        {job.expression}
                                    </span>
                                    {' — '}
                                    {describeCron(job.expression) ??
                                        'Custom schedule'}
                                    {job.description
                                        ? ` · ${job.description}`
                                        : ''}
                                </span>
                            </div>
                            {canManage ? (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    className="text-destructive"
                                    aria-label={`Delete cron job ${job.command}`}
                                    onClick={() => {
                                        if (
                                            window.confirm(
                                                'Delete this cron job? It stops running.',
                                            )
                                        ) {
                                            router.delete(
                                                `${base}/${job.ulid}`,
                                                { preserveScroll: true },
                                            );
                                        }
                                    }}
                                >
                                    Delete
                                </Button>
                            ) : null}
                        </li>
                    ))}
                </ul>
            )}

            {canManage && laravelApps.some((app) => !app.hasScheduler) ? (
                <div className="flex flex-wrap gap-2">
                    {laravelApps
                        .filter((app) => !app.hasScheduler)
                        .map((app) => (
                            <Button
                                key={app.ulid}
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    router.post(
                                        base,
                                        { scheduler_for: app.ulid },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Add Laravel scheduler for {app.name}
                            </Button>
                        ))}
                    <InputError message={errors.scheduler_for} />
                </div>
            ) : null}

            {canManage ? (
                <form
                    onSubmit={add}
                    className="flex flex-col gap-3 rounded-lg border bg-card p-4"
                >
                    <h2 className="text-base font-semibold">New cron job</h2>
                    <div
                        className="flex flex-wrap gap-2"
                        role="group"
                        aria-label="Presets"
                    >
                        {Object.entries(presets).map(([key, expression]) => (
                            <Button
                                key={key}
                                type="button"
                                size="sm"
                                variant={
                                    form.data.expression === expression
                                        ? 'default'
                                        : 'outline'
                                }
                                onClick={() =>
                                    form.setData('expression', expression)
                                }
                            >
                                {PRESET_LABELS[key] ?? key}
                            </Button>
                        ))}
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="cron-expression">Schedule</Label>
                        <Input
                            id="cron-expression"
                            value={form.data.expression}
                            onChange={(e) =>
                                form.setData('expression', e.target.value)
                            }
                            className="max-w-xs font-mono text-sm"
                            spellCheck={false}
                            autoComplete="off"
                        />
                        <p
                            className="text-sm text-muted-foreground"
                            aria-live="polite"
                        >
                            {preview ??
                                'Use five fields: minute, hour, day, month, weekday.'}
                        </p>
                        <InputError message={errors.expression} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="cron-command">Command</Label>
                        <Input
                            id="cron-command"
                            value={form.data.command}
                            onChange={(e) =>
                                form.setData('command', e.target.value)
                            }
                            placeholder="php /home/upentra/apps/shop/current/artisan report:send"
                            className="font-mono text-sm"
                            spellCheck={false}
                            autoComplete="off"
                        />
                        <InputError message={errors.command} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="cron-description">
                            Description (optional)
                        </Label>
                        <Input
                            id="cron-description"
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                            className="max-w-md"
                        />
                    </div>
                    <div>
                        <Button disabled={form.processing}>Add cron job</Button>
                    </div>
                </form>
            ) : null}
        </div>
    );
}
