import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';

type EventOption = { value: string; label: string };
type MemberSettings = { name: string; email: string; events: string[] };

export default function TeamNotifications({
    team,
    events,
    mine,
    members,
}: {
    team: { ulid: string; name: string };
    events: EventOption[];
    mine: string[];
    members: MemberSettings[] | null;
}) {
    const form = useForm({ events: mine });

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
            </div>
        </>
    );
}
