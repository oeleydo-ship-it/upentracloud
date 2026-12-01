import { Form, Head, usePage } from '@inertiajs/react';
import { CheckCircle2, XCircle } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { environment, migrate, store } from '@/routes/install';

type Check = {
    group: string;
    name: string;
    ok: boolean;
    detail: string;
    required: boolean;
};

type Props = {
    step: 'environment' | 'database' | 'migrate' | 'account';
    databaseError: string | null;
    pendingMigrations: number;
    requirements: Check[];
    requirementsPass: boolean;
    defaultAppName: string;
    passwordRules: string;
};

const steps: { key: Props['step'] | 'database'; label: string }[] = [
    { key: 'environment', label: 'Server & database' },
    { key: 'migrate', label: 'Create tables' },
    { key: 'account', label: 'Super admin' },
];

export default function Install(props: Props) {
    const current = props.step === 'database' ? 'environment' : props.step;
    const currentIndex = steps.findIndex((s) => s.key === current);

    return (
        <>
            <Head title="Set up" />
            <ol className="mb-6 flex items-center justify-between gap-2 text-xs">
                {steps.map((s, i) => (
                    <li
                        key={s.key}
                        className={
                            i === currentIndex
                                ? 'font-semibold text-foreground'
                                : i < currentIndex
                                  ? 'text-muted-foreground line-through'
                                  : 'text-muted-foreground'
                        }
                    >
                        {i + 1}. {s.label}
                    </li>
                ))}
            </ol>

            {props.step === 'environment' && <EnvironmentStep {...props} />}
            {props.step === 'database' && <DatabaseErrorStep {...props} />}
            {props.step === 'migrate' && <MigrateStep {...props} />}
            {props.step === 'account' && <AccountStep {...props} />}
        </>
    );
}

function Requirements({ checks }: { checks: Check[] }) {
    const failing = checks.filter((c) => !c.ok);

    return (
        <details
            className="rounded-md border p-3 text-sm"
            open={failing.some((c) => c.required)}
        >
            <summary className="cursor-pointer font-medium">
                Server requirements{' '}
                {failing.length === 0
                    ? '— all met'
                    : `— ${failing.length} to look at`}
            </summary>
            <ul className="mt-3 grid gap-1.5">
                {checks.map((c) => (
                    <li
                        key={c.group + c.name}
                        className="flex items-start gap-2"
                    >
                        {c.ok ? (
                            <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-emerald-600" />
                        ) : (
                            <XCircle
                                className={`mt-0.5 size-4 shrink-0 ${c.required ? 'text-destructive' : 'text-amber-500'}`}
                            />
                        )}
                        <span>
                            <span className="font-medium">{c.name}</span>
                            {c.detail ? (
                                <span className="text-muted-foreground">
                                    {' '}
                                    — {c.detail}
                                </span>
                            ) : null}
                            {!c.ok && !c.required ? (
                                <span className="text-muted-foreground">
                                    {' '}
                                    (optional)
                                </span>
                            ) : null}
                        </span>
                    </li>
                ))}
            </ul>
        </details>
    );
}

function EnvironmentStep({ requirements, requirementsPass }: Props) {
    const [driver, setDriver] = useState('mysql');

    return (
        <div className="grid gap-6">
            <Requirements checks={requirements} />

            {!requirementsPass ? (
                <p className="text-sm text-destructive">
                    Fix the failed requirements above (cPanel → Select PHP
                    Version / MultiPHP), then reload this page.
                </p>
            ) : (
                <Form
                    {...environment.form()}
                    disableWhileProcessing
                    className="grid gap-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <p className="text-sm text-muted-foreground">
                                Create a database and user in cPanel → MySQL
                                Databases, give the user all privileges, then
                                enter them here. They're saved to .env.
                            </p>
                            <div className="grid grid-cols-3 gap-3">
                                <div className="col-span-2 grid gap-2">
                                    <Label htmlFor="db_driver">Database</Label>
                                    <select
                                        id="db_driver"
                                        name="db_driver"
                                        value={driver}
                                        onChange={(e) =>
                                            setDriver(e.target.value)
                                        }
                                        className="h-9 rounded-md border bg-transparent px-3 text-sm"
                                    >
                                        <option value="mysql">MySQL</option>
                                        <option value="mariadb">MariaDB</option>
                                        <option value="pgsql">PostgreSQL</option>
                                    </select>
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="db_port">Port</Label>
                                    <Input
                                        id="db_port"
                                        name="db_port"
                                        inputMode="numeric"
                                        required
                                        key={driver}
                                        defaultValue={
                                            driver === 'pgsql' ? '5432' : '3306'
                                        }
                                    />
                                </div>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="db_host">Host</Label>
                                <Input
                                    id="db_host"
                                    name="db_host"
                                    required
                                    defaultValue="localhost"
                                />
                                <InputError message={errors.db_host} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="db_database">
                                    Database name
                                </Label>
                                <Input
                                    id="db_database"
                                    name="db_database"
                                    required
                                    placeholder="cpaneluser_upentra"
                                />
                                <InputError message={errors.db_database} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="db_username">Username</Label>
                                <Input
                                    id="db_username"
                                    name="db_username"
                                    required
                                    autoComplete="off"
                                />
                                <InputError message={errors.db_username} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="db_password">Password</Label>
                                <PasswordInput
                                    id="db_password"
                                    name="db_password"
                                    autoComplete="off"
                                />
                                <InputError message={errors.db_password} />
                            </div>
                            <Button type="submit" className="mt-2 w-full">
                                {processing && <Spinner />}
                                Test connection & save
                            </Button>
                        </>
                    )}
                </Form>
            )}
        </div>
    );
}

function DatabaseErrorStep({ databaseError }: Props) {
    return (
        <div className="grid gap-3 text-sm">
            <p className="font-medium text-destructive">
                Can't reach the database.
            </p>
            <p className="text-muted-foreground">
                Check the DB_* values in your .env file (or your host's
                environment variables), then reload this page. Set APP_DEBUG=true
                temporarily to see the driver's error here.
            </p>
            {databaseError ? (
                <pre className="rounded-md bg-muted p-3 text-xs whitespace-pre-wrap">
                    {databaseError}
                </pre>
            ) : null}
        </div>
    );
}

function MigrateStep({ pendingMigrations }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;

    return (
        <Form {...migrate.form()} disableWhileProcessing className="grid gap-4">
            {({ processing }) => (
                <>
                    <p className="text-sm text-muted-foreground">
                        The database is connected. Create its tables (
                        {pendingMigrations} migrations). This can take a minute.
                    </p>
                    <InputError message={errors.migrate} />
                    <Button type="submit" className="w-full">
                        {processing && <Spinner />}
                        Run migrations
                    </Button>
                </>
            )}
        </Form>
    );
}

function AccountStep({ defaultAppName, passwordRules }: Props) {
    return (
        <Form
            {...store.form()}
            resetOnSuccess={['password', 'password_confirmation']}
            disableWhileProcessing
            className="flex flex-col gap-6"
        >
            {({ processing, errors }) => (
                <div className="grid gap-6">
                    <div className="grid gap-2">
                        <Label htmlFor="app_name">App name</Label>
                        <Input
                            id="app_name"
                            type="text"
                            required
                            autoFocus
                            maxLength={60}
                            name="app_name"
                            defaultValue={defaultAppName}
                            placeholder="Upentra Cloud"
                        />
                        <p className="text-xs text-muted-foreground">
                            Shown in page titles and emails. You can change it
                            later in Admin → Settings.
                        </p>
                        <InputError message={errors.app_name} />
                    </div>

                    <div className="border-t pt-6 text-sm font-medium">
                        Super admin account
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <Input
                            id="name"
                            type="text"
                            required
                            autoComplete="name"
                            name="name"
                            placeholder="Full name"
                        />
                        <InputError message={errors.name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="email">
                            Email address (your username)
                        </Label>
                        <Input
                            id="email"
                            type="email"
                            required
                            autoComplete="email"
                            name="email"
                            placeholder="admin@example.com"
                        />
                        <InputError message={errors.email} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="password">Password</Label>
                        <PasswordInput
                            id="password"
                            required
                            autoComplete="new-password"
                            name="password"
                            placeholder="Password"
                            passwordrules={passwordRules}
                        />
                        <InputError message={errors.password} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="password_confirmation">
                            Confirm password
                        </Label>
                        <PasswordInput
                            id="password_confirmation"
                            required
                            autoComplete="new-password"
                            name="password_confirmation"
                            placeholder="Confirm password"
                            passwordrules={passwordRules}
                        />
                        <InputError message={errors.password_confirmation} />
                    </div>

                    <Button
                        type="submit"
                        className="mt-2 w-full"
                        data-test="install-button"
                    >
                        {processing && <Spinner />}
                        Finish setup
                    </Button>
                </div>
            )}
        </Form>
    );
}

Install.layout = {
    title: 'Set up your control panel',
    description:
        'Name your installation and create the first super admin. This page locks once setup is done.',
};
