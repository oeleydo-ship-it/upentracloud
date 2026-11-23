import { router, useForm, usePage } from '@inertiajs/react';
import { Check, Copy } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useClipboard } from '@/hooks/use-clipboard';
import type {
    DatabaseEngine,
    DatabaseRow,
    DatabaseUserRow,
    OneTimePassword,
} from '@/types/operate';

const SELECT =
    'h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

/** Asks for the exact name before a delete is sent; the server checks it too. */
function confirmTyped(name: string, what: string): string | null {
    const typed = window.prompt(
        `Type ${name} to delete this ${what}. This can't be undone.`,
    );

    return typed === name ? typed : null;
}

function PasswordBox({ password }: { password: OneTimePassword }) {
    const [copied, copy] = useClipboard();

    return (
        <div
            role="status"
            className="flex flex-col gap-2 rounded-lg border border-signal/40 bg-signal/5 p-4"
        >
            <p className="font-medium">Password for {password.username}</p>
            <div className="flex items-center gap-2">
                <code className="min-w-0 flex-1 truncate rounded-md border bg-card px-3 py-2 font-mono text-sm">
                    {password.password}
                </code>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => copy(password.password)}
                >
                    {copied === password.password ? (
                        <Check className="size-4" />
                    ) : (
                        <Copy className="size-4" />
                    )}
                    {copied === password.password ? 'Copied' : 'Copy'}
                </Button>
            </div>
            <p className="text-sm text-muted-foreground">
                Copy it now. You won't see it again; if it's lost, change the
                password.
            </p>
        </div>
    );
}

function Access({
    serverUlid,
    user,
    databases,
    canManage,
}: {
    serverUlid: string;
    user: DatabaseUserRow;
    databases: DatabaseRow[];
    canManage: boolean;
}) {
    const usable = databases.filter((db) => db.engine === user.engine);
    const [chosen, setChosen] = useState<string[]>(user.databases);
    const changed =
        chosen.length !== user.databases.length ||
        chosen.some((u) => !user.databases.includes(u));

    if (usable.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                No databases to grant yet.
            </p>
        );
    }

    return (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
            {usable.map((db) => (
                <label
                    key={db.ulid}
                    className="flex items-center gap-2 text-sm"
                >
                    <Checkbox
                        checked={chosen.includes(db.ulid)}
                        disabled={!canManage}
                        onCheckedChange={(on) =>
                            setChosen((prev) =>
                                on === true
                                    ? [...prev, db.ulid]
                                    : prev.filter((u) => u !== db.ulid),
                            )
                        }
                    />
                    <span className="font-mono">{db.name}</span>
                </label>
            ))}
            {canManage && changed ? (
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() =>
                        router.put(
                            `/servers/${serverUlid}/database-users/${user.ulid}`,
                            { databases: chosen },
                            { preserveScroll: true },
                        )
                    }
                >
                    Save access
                </Button>
            ) : null}
        </div>
    );
}

export function DatabasesPanel({
    serverUlid,
    databases,
    users,
    postgresInstalled,
    canManage,
    password,
}: {
    serverUlid: string;
    databases: DatabaseRow[];
    users: DatabaseUserRow[];
    postgresInstalled: boolean;
    canManage: boolean;
    password: OneTimePassword | null;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const engines: DatabaseEngine[] = postgresInstalled
        ? ['mysql', 'postgresql']
        : ['mysql'];
    const dbForm = useForm({ name: '', engine: 'mysql' as DatabaseEngine });
    const userForm = useForm({
        username: '',
        engine: 'mysql' as DatabaseEngine,
        databases: [] as string[],
    });
    const base = `/servers/${serverUlid}`;

    const createDatabase = (event: FormEvent) => {
        event.preventDefault();
        dbForm.post(`${base}/databases`, {
            preserveScroll: true,
            onSuccess: () => dbForm.reset('name'),
        });
    };
    const createUser = (event: FormEvent) => {
        event.preventDefault();
        userForm.post(`${base}/database-users`, {
            preserveScroll: true,
            onSuccess: () => userForm.reset('username', 'databases'),
        });
    };

    return (
        <div className="flex max-w-4xl flex-col gap-8">
            {password ? <PasswordBox password={password} /> : null}

            <section
                aria-labelledby="databases"
                className="flex flex-col gap-3"
            >
                <h2 id="databases" className="text-base font-semibold">
                    Databases
                </h2>
                {databases.length === 0 ? (
                    <p className="text-muted-foreground">
                        No databases on this server yet.
                    </p>
                ) : (
                    <ul className="divide-y rounded-lg border bg-card">
                        {databases.map((db) => (
                            <li
                                key={db.ulid}
                                className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3"
                            >
                                <span className="font-mono text-sm font-medium">
                                    {db.name}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {db.engineLabel}
                                </span>
                                <span className="font-mono text-xs text-muted-foreground">{`${db.host}:${db.port}`}</span>
                                <span className="min-w-0 flex-1 truncate text-xs text-muted-foreground">
                                    {db.users.length > 0
                                        ? `Users: ${db.users.join(', ')}`
                                        : 'No users yet'}
                                </span>
                                {canManage ? (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        className="text-destructive"
                                        aria-label={`Delete ${db.name}`}
                                        onClick={() => {
                                            const confirm = confirmTyped(
                                                db.name,
                                                'database and all its data',
                                            );
                                            if (confirm) {
                                                router.delete(
                                                    `${base}/databases/${db.ulid}`,
                                                    {
                                                        data: { confirm },
                                                        preserveScroll: true,
                                                    },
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
                <InputError message={errors.confirm} />

                {canManage ? (
                    <form
                        onSubmit={createDatabase}
                        className="flex flex-col gap-2"
                    >
                        <Label htmlFor="db-name">New database</Label>
                        <div className="flex max-w-lg flex-wrap gap-2">
                            <Input
                                id="db-name"
                                value={dbForm.data.name}
                                onChange={(e) =>
                                    dbForm.setData('name', e.target.value)
                                }
                                placeholder="shop"
                                className="w-48 font-mono text-sm"
                                autoComplete="off"
                                spellCheck={false}
                            />
                            {engines.length > 1 ? (
                                <select
                                    aria-label="Engine"
                                    className={SELECT}
                                    value={dbForm.data.engine}
                                    onChange={(e) =>
                                        dbForm.setData(
                                            'engine',
                                            e.target.value as DatabaseEngine,
                                        )
                                    }
                                >
                                    <option value="mysql">MySQL</option>
                                    <option value="postgresql">
                                        PostgreSQL
                                    </option>
                                </select>
                            ) : null}
                            <Button disabled={dbForm.processing}>
                                Create database
                            </Button>
                        </div>
                        <InputError message={errors.name} />
                    </form>
                ) : null}

                {canManage && !postgresInstalled ? (
                    <div className="flex flex-wrap items-center gap-3 text-sm text-muted-foreground">
                        <span>
                            Need PostgreSQL? It takes a few minutes to install.
                        </span>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                router.post(
                                    `${base}/postgres`,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Install PostgreSQL
                        </Button>
                        <InputError message={errors.engine} />
                    </div>
                ) : null}
            </section>

            <section aria-labelledby="db-users" className="flex flex-col gap-3">
                <h2 id="db-users" className="text-base font-semibold">
                    Users
                </h2>
                {users.length === 0 ? (
                    <p className="text-muted-foreground">
                        No database users yet.
                    </p>
                ) : (
                    <ul className="divide-y rounded-lg border bg-card">
                        {users.map((user) => (
                            <li
                                key={user.ulid}
                                className="flex flex-col gap-2 px-4 py-3"
                            >
                                <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                                    <span className="font-mono text-sm font-medium">
                                        {user.username}
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                        {user.engine === 'mysql'
                                            ? 'MySQL'
                                            : 'PostgreSQL'}
                                    </span>
                                    <span className="flex-1" />
                                    {canManage ? (
                                        <>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                aria-label={`Rotate password for ${user.username}`}
                                                onClick={() => {
                                                    if (
                                                        window.confirm(
                                                            `Change the password for ${user.username}? Apps using the old one stop connecting until you update them.`,
                                                        )
                                                    ) {
                                                        router.post(
                                                            `${base}/database-users/${user.ulid}/rotate`,
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        );
                                                    }
                                                }}
                                            >
                                                Change password
                                            </Button>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                className="text-destructive"
                                                aria-label={`Delete ${user.username}`}
                                                onClick={() => {
                                                    const confirm =
                                                        confirmTyped(
                                                            user.username,
                                                            'user',
                                                        );
                                                    if (confirm) {
                                                        router.delete(
                                                            `${base}/database-users/${user.ulid}`,
                                                            {
                                                                data: {
                                                                    confirm,
                                                                },
                                                                preserveScroll: true,
                                                            },
                                                        );
                                                    }
                                                }}
                                            >
                                                Delete
                                            </Button>
                                        </>
                                    ) : null}
                                </div>
                                <Access
                                    serverUlid={serverUlid}
                                    user={user}
                                    databases={databases}
                                    canManage={canManage}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                <InputError message={errors.databases ?? errors.password} />

                {canManage ? (
                    <form onSubmit={createUser} className="flex flex-col gap-2">
                        <Label htmlFor="db-user">New user</Label>
                        <div className="flex max-w-lg flex-wrap gap-2">
                            <Input
                                id="db-user"
                                value={userForm.data.username}
                                onChange={(e) =>
                                    userForm.setData('username', e.target.value)
                                }
                                placeholder="shop_app"
                                className="w-48 font-mono text-sm"
                                autoComplete="off"
                                spellCheck={false}
                            />
                            {engines.length > 1 ? (
                                <select
                                    aria-label="User engine"
                                    className={SELECT}
                                    value={userForm.data.engine}
                                    onChange={(e) =>
                                        userForm.setData({
                                            ...userForm.data,
                                            engine: e.target
                                                .value as DatabaseEngine,
                                            databases: [],
                                        })
                                    }
                                >
                                    <option value="mysql">MySQL</option>
                                    <option value="postgresql">
                                        PostgreSQL
                                    </option>
                                </select>
                            ) : null}
                            <Button disabled={userForm.processing}>
                                Create user
                            </Button>
                        </div>
                        <div className="flex flex-wrap gap-x-4 gap-y-2">
                            {databases
                                .filter(
                                    (db) => db.engine === userForm.data.engine,
                                )
                                .map((db) => (
                                    <label
                                        key={db.ulid}
                                        className="flex items-center gap-2 text-sm"
                                    >
                                        <Checkbox
                                            checked={userForm.data.databases.includes(
                                                db.ulid,
                                            )}
                                            onCheckedChange={(on) =>
                                                userForm.setData(
                                                    'databases',
                                                    on === true
                                                        ? [
                                                              ...userForm.data
                                                                  .databases,
                                                              db.ulid,
                                                          ]
                                                        : userForm.data.databases.filter(
                                                              (u) =>
                                                                  u !== db.ulid,
                                                          ),
                                                )
                                            }
                                        />
                                        <span className="font-mono">
                                            {db.name}
                                        </span>
                                    </label>
                                ))}
                        </div>
                        <InputError message={errors.username} />
                        <p className="text-xs text-muted-foreground">
                            Databases listen on this server only (127.0.0.1).
                            Use them from apps on the same server.
                        </p>
                    </form>
                ) : null}
            </section>
        </div>
    );
}
