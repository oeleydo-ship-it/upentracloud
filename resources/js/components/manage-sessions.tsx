import { Form } from '@inertiajs/react';
import { Monitor } from 'lucide-react';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

export type BrowserSession = {
    id: string;
    ip_address: string | null;
    agent: string;
    is_current: boolean;
    last_active: string;
};

export type Props = {
    sessions?: BrowserSession[];
};

export default function ManageSessions({ sessions = [] }: Props) {
    const others = sessions.filter((session) => !session.is_current);

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title="Browser sessions"
                description="Where you are signed in. Sign out anywhere you don't recognise."
            />

            {sessions.length > 0 && (
                <ul className="divide-y rounded-lg border">
                    {sessions.map((session) => (
                        <li
                            key={session.id}
                            className="flex items-center gap-3 p-3 text-sm"
                        >
                            <Monitor className="h-5 w-5 shrink-0 text-muted-foreground" />
                            <div className="min-w-0 flex-1">
                                <p className="truncate" title={session.agent}>
                                    {session.agent || 'Unknown device'}
                                </p>
                                <p className="text-muted-foreground">
                                    {session.ip_address ?? 'Unknown IP'} ·{' '}
                                    {session.is_current ? (
                                        <span className="font-medium text-green-600 dark:text-green-400">
                                            This device
                                        </span>
                                    ) : (
                                        `Last active ${session.last_active}`
                                    )}
                                </p>
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            <Form
                {...SecurityController.destroyOtherSessions.form()}
                options={{ preserveScroll: true }}
                resetOnError
                resetOnSuccess
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="sessions_password">
                                Confirm with your password
                            </Label>
                            <PasswordInput
                                id="sessions_password"
                                name="password"
                                className="mt-1 block w-full"
                                autoComplete="current-password"
                                placeholder="Password"
                            />
                            <InputError message={errors.password} />
                        </div>

                        <Button
                            variant="outline"
                            disabled={processing}
                            data-test="logout-other-sessions-button"
                        >
                            Sign out other sessions
                            {others.length > 0 ? ` (${others.length})` : ''}
                        </Button>
                    </>
                )}
            </Form>
        </div>
    );
}
