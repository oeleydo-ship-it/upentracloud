import { Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    Archive,
    Check,
    CheckCircle2,
    Copy,
    Database,
    KeyRound,
    Link2,
    RefreshCw,
    Terminal,
    Unlink,
    UserMinus,
    UserPlus,
    XCircle,
} from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useClipboard } from '@/hooks/use-clipboard';
import type {
    ConnectedAppBadge,
    DatabaseEngine,
    DatabaseUserRow,
    OneTimePassword,
} from '@/types/operate';

export type ConnectableDatabase = {
    ulid: string;
    name: string;
    engine: DatabaseEngine;
    engineLabel: string;
    host: string;
    port: number;
    users: string[];
    connectedApps?: ConnectedAppBadge[];
    serverUlid: string;
    serverName: string;
    serverIpv4?: string | null;
    serverSshPort?: number;
    canManage?: boolean;
};

export type ServerAppOption = {
    ulid: string;
    name: string;
    typeLabel: string;
};

export type ConnectionCheckResult = {
    connected: boolean;
    engineVersion?: string;
    tables?: number;
    sizeMb?: string;
    message: string;
};

export type DatabaseBackupResult = {
    ok: boolean;
    path?: string;
    bytes?: number;
    message: string;
};

function xsrfToken(): string | undefined {
    const raw = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];
    return raw ? decodeURIComponent(raw) : undefined;
}

export async function verifyDatabaseOnServer(
    serverUlid: string,
    databaseUlid: string,
): Promise<ConnectionCheckResult> {
    const xsrf = xsrfToken();

    try {
        const res = await fetch(
            `/servers/${serverUlid}/databases/${databaseUlid}/test`,
            {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
                },
                body: JSON.stringify({}),
            },
        );
        const json = (await res.json()) as ConnectionCheckResult;
        return {
            connected: Boolean(res.ok && json.connected),
            engineVersion: json.engineVersion,
            tables: json.tables,
            sizeMb: json.sizeMb,
            message:
                json.message ??
                (res.ok
                    ? 'Database is reachable on server.'
                    : 'Database connection check failed.'),
        };
    } catch {
        return {
            connected: false,
            message: 'Network error while checking server database connection.',
        };
    }
}

export async function triggerDatabaseBackup(
    serverUlid: string,
    databaseUlid: string,
): Promise<DatabaseBackupResult> {
    const xsrf = xsrfToken();

    try {
        const res = await fetch(
            `/servers/${serverUlid}/databases/${databaseUlid}/backup`,
            {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
                },
                body: JSON.stringify({}),
            },
        );
        const json = (await res.json()) as DatabaseBackupResult;
        return {
            ok: Boolean(res.ok && json.ok),
            path: json.path,
            bytes: json.bytes,
            message:
                json.message ??
                (res.ok
                    ? 'Database backup created on server.'
                    : 'Database backup failed.'),
        };
    } catch {
        return {
            ok: false,
            message: 'Network error while triggering database backup.',
        };
    }
}

export function DatabaseConnectDialog({
    open,
    onOpenChange,
    db,
    serverUsers,
    serverApps,
    canManage,
    password,
    initialCheck,
    onCheckResult,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    db: ConnectableDatabase | null;
    serverUsers: DatabaseUserRow[];
    serverApps: ServerAppOption[];
    canManage: boolean;
    password: OneTimePassword | null;
    initialCheck?: ConnectionCheckResult | null;
    onCheckResult?: (dbUlid: string, res: ConnectionCheckResult) => void;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [copied, copy] = useClipboard();

    const [checking, setChecking] = useState(false);
    const [checkResult, setCheckResult] =
        useState<ConnectionCheckResult | null>(initialCheck ?? null);

    const [newUsername, setNewUsername] = useState('');
    const [creatingUser, setCreatingUser] = useState(false);

    const [selectedApp, setSelectedApp] = useState('');
    const [selectedUserUlid, setSelectedUserUlid] = useState('');
    const [linkNewUsername, setLinkNewUsername] = useState('');
    const [linkingApp, setLinkingApp] = useState(false);
    const [disconnectingAppUlid, setDisconnectingAppUlid] = useState<
        string | null
    >(null);
    const [backingUp, setBackingUp] = useState(false);
    const [backupResult, setBackupResult] =
        useState<DatabaseBackupResult | null>(null);

    useEffect(() => {
        setCheckResult(initialCheck ?? null);
        setBackupResult(null);
        setLinkNewUsername('');
        if (db) {
            const suggested = `${db.name}_user`
                .replace(/[^a-z0-9_]/g, '_')
                .slice(0, 28);
            setNewUsername(suggested);
            setSelectedApp(serverApps[0]?.ulid ?? '');
            const matchingUsers = serverUsers.filter(
                (u) => u.engine === db.engine,
            );
            const grantedFirst =
                matchingUsers.find((u) => u.databases.includes(db.ulid)) ??
                matchingUsers[0];
            setSelectedUserUlid(grantedFirst?.ulid ?? '');
        }
    }, [db, initialCheck, serverApps, serverUsers]);

    if (!db) {
        return null;
    }

    const engineUsers = serverUsers.filter((u) => u.engine === db.engine);
    const grantedUsers = engineUsers.filter((u) =>
        u.databases.includes(db.ulid),
    );
    const activeUsername =
        password?.username ??
        grantedUsers[0]?.username ??
        db.users[0] ??
        `${db.name}_user`;
    const activePassword = password?.password ?? '<your-db-password>';

    const sshPort = db.serverSshPort ?? 22;
    const localTunnelPort = db.engine === 'mysql' ? 3307 : 5433;
    const sshTunnelCmd = db.serverIpv4
        ? sshPort !== 22
            ? `ssh -p ${sshPort} -N -L ${localTunnelPort}:127.0.0.1:${db.port} root@${db.serverIpv4}`
            : `ssh -N -L ${localTunnelPort}:127.0.0.1:${db.port} root@${db.serverIpv4}`
        : null;

    const envSnippet = [
        `DB_CONNECTION=${db.engine === 'mysql' ? 'mysql' : 'pgsql'}`,
        `DB_HOST=${db.host}`,
        `DB_PORT=${db.port}`,
        `DB_DATABASE=${db.name}`,
        `DB_USERNAME=${activeUsername}`,
        `DB_PASSWORD=${activePassword}`,
    ].join('\n');

    const uriScheme = db.engine === 'mysql' ? 'mysql' : 'postgresql';
    const connectionUri = `${uriScheme}://${activeUsername}:${activePassword}@${db.host}:${db.port}/${db.name}`;

    const runCheck = async () => {
        setChecking(true);
        const res = await verifyDatabaseOnServer(db.serverUlid, db.ulid);
        setCheckResult(res);
        onCheckResult?.(db.ulid, res);
        setChecking(false);
    };

    const handleCreateUser = (e: FormEvent) => {
        e.preventDefault();
        const trimmed = newUsername.trim();
        if (!trimmed) {
            return;
        }
        setCreatingUser(true);
        router.post(
            `/servers/${db.serverUlid}/database-users`,
            {
                username: trimmed,
                engine: db.engine,
                databases: [db.ulid],
            },
            {
                preserveScroll: true,
                onFinish: () => setCreatingUser(false),
            },
        );
    };

    const handleRotatePassword = (userUlid: string, username: string) => {
        if (
            window.confirm(
                `Generate a new password for ${username}? Existing apps using ${username} will need the updated password.`,
            )
        ) {
            router.post(
                `/servers/${db.serverUlid}/database-users/${userUlid}/rotate`,
                {},
                { preserveScroll: true },
            );
        }
    };

    const handleGrantExisting = (user: DatabaseUserRow) => {
        const nextDbs = user.databases.includes(db.ulid)
            ? user.databases
            : [...user.databases, db.ulid];
        router.put(
            `/servers/${db.serverUlid}/database-users/${user.ulid}`,
            { databases: nextDbs },
            { preserveScroll: true },
        );
    };

    const handleRevokeUser = (user: DatabaseUserRow) => {
        const nextDbs = user.databases.filter((id) => id !== db.ulid);
        router.put(
            `/servers/${db.serverUlid}/database-users/${user.ulid}`,
            { databases: nextDbs },
            { preserveScroll: true },
        );
    };

    const handleLinkApp = (e: FormEvent) => {
        e.preventDefault();
        if (!selectedApp) {
            return;
        }
        setLinkingApp(true);
        router.post(
            `/servers/${db.serverUlid}/databases/${db.ulid}/connect-app`,
            {
                application_ulid: selectedApp,
                database_user_ulid: selectedUserUlid || null,
                ...(selectedUserUlid === '' && linkNewUsername.trim() !== ''
                    ? { new_username: linkNewUsername.trim() }
                    : {}),
            },
            {
                preserveScroll: true,
                onFinish: () => setLinkingApp(false),
            },
        );
    };

    const handleDisconnectApp = (appUlid: string) => {
        setDisconnectingAppUlid(appUlid);
        router.post(
            `/servers/${db.serverUlid}/databases/${db.ulid}/disconnect-app`,
            { application_ulid: appUlid },
            {
                preserveScroll: true,
                onFinish: () => setDisconnectingAppUlid(null),
            },
        );
    };

    const handleBackup = async () => {
        setBackingUp(true);
        const res = await triggerDatabaseBackup(db.serverUlid, db.ulid);
        setBackupResult(res);
        setBackingUp(false);
    };

    const connectedApps = db.connectedApps ?? [];
    const connectedAppUlids = new Set(connectedApps.map((a) => a.ulid));
    const isSelectedAppConnected = connectedAppUlids.has(selectedApp);

    const localDumpCmd =
        db.engine === 'mysql'
            ? `mysqldump --protocol=socket -u root --single-transaction --quick ${db.name} | gzip > ${db.name}_$(date +%F).sql.gz`
            : `sudo -u postgres pg_dump ${db.name} | gzip > ${db.name}_$(date +%F).sql.gz`;
    const sshDumpCmd = db.serverIpv4
        ? `ssh ${sshPort !== 22 ? `-p ${sshPort} ` : ''}root@${db.serverIpv4} "${
              db.engine === 'mysql'
                  ? `mysqldump --protocol=socket -u root --single-transaction --quick ${db.name} | gzip`
                  : `sudo -u postgres pg_dump ${db.name} | gzip`
          }" > ${db.name}.sql.gz`
        : null;
    const scpBackupCmd =
        backupResult?.ok && backupResult.path && db.serverIpv4
            ? `scp ${sshPort !== 22 ? `-P ${sshPort} ` : ''}root@${db.serverIpv4}:${backupResult.path} .`
            : null;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2 text-lg">
                        <Database className="size-5 text-primary" />
                        Connect to{' '}
                        <span className="font-mono text-primary">
                            {db.name}
                        </span>{' '}
                        on {db.serverName}
                    </DialogTitle>
                    <DialogDescription>
                        Verify server connectivity, attach a database user, link
                        directly to an app on {db.serverName}, or connect via
                        SSH tunnel from your computer.
                    </DialogDescription>
                </DialogHeader>

                <div className="flex flex-col gap-5">
                    {/* 1. LIVE SERVER CONNECTION CHECK */}
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-muted/30 p-3.5">
                        <div className="flex items-center gap-2.5 text-xs">
                            {checkResult ? (
                                checkResult.connected ? (
                                    <CheckCircle2 className="size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                ) : (
                                    <XCircle className="size-4 shrink-0 text-destructive" />
                                )
                            ) : (
                                <Activity className="size-4 shrink-0 text-primary" />
                            )}
                            <div>
                                <div className="font-semibold text-foreground">
                                    {checkResult
                                        ? checkResult.connected
                                            ? `Connected on ${db.serverName} (${db.serverIpv4 ?? db.host})`
                                            : 'Connection check failed'
                                        : `${db.engineLabel} on ${db.serverName} (${db.host}:${db.port})`}
                                </div>
                                <div className="text-muted-foreground">
                                    {checkResult
                                        ? checkResult.connected
                                            ? `Engine v${checkResult.engineVersion} · ${checkResult.tables ?? 0} tables · ${checkResult.sizeMb ?? '0.00'} MB`
                                            : checkResult.message
                                        : 'Click Verify Connection to test live socket reachability on the server.'}
                                </div>
                            </div>
                        </div>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            disabled={checking}
                            onClick={() => void runCheck()}
                        >
                            <RefreshCw
                                className={`mr-1.5 size-3.5 ${checking ? 'animate-spin' : ''}`}
                            />
                            {checking ? 'Checking…' : 'Verify Connection'}
                        </Button>
                    </div>

                    {/* ONE-TIME PASSWORD ALERT */}
                    {password ? (
                        <div className="rounded-lg border border-emerald-500/40 bg-emerald-500/10 p-4">
                            <div className="flex items-center gap-2 text-xs font-semibold text-emerald-800 dark:text-emerald-300">
                                <KeyRound className="size-4" />
                                New credentials generated for{' '}
                                <span className="font-mono">
                                    {password.username}
                                </span>{' '}
                                (copy now — shown once)
                            </div>
                            <div className="mt-2 flex items-center gap-2">
                                <code className="min-w-0 flex-1 truncate rounded border bg-card px-3 py-1.5 font-mono text-xs">
                                    {password.password}
                                </code>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => copy(password.password)}
                                >
                                    {copied === password.password ? (
                                        <Check className="mr-1 size-3.5 text-live" />
                                    ) : (
                                        <Copy className="mr-1 size-3.5" />
                                    )}
                                    {copied === password.password
                                        ? 'Copied'
                                        : 'Copy Password'}
                                </Button>
                            </div>
                        </div>
                    ) : null}

                    {/* 2. DATABASE USER ACCESS */}
                    <section className="rounded-lg border bg-card p-4">
                        <h3 className="flex items-center gap-2 text-sm font-semibold">
                            <UserPlus className="size-4 text-primary" />
                            1. Database User Access
                        </h3>

                        {grantedUsers.length === 0 && db.users.length === 0 ? (
                            <p className="mt-1 text-xs text-amber-600 dark:text-amber-400">
                                No user has access to{' '}
                                <code className="font-mono">{db.name}</code>{' '}
                                yet. Create or grant a user below so apps and
                                clients can authenticate.
                            </p>
                        ) : (
                            <div className="mt-2.5 space-y-2">
                                {grantedUsers.map((u) => (
                                    <div
                                        key={u.ulid}
                                        className="flex items-center justify-between rounded-md border bg-muted/20 px-3 py-2 text-xs"
                                    >
                                        <span className="font-mono font-medium">
                                            {u.username}
                                        </span>
                                        {canManage ? (
                                            <div className="flex items-center gap-1.5">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7 text-xs"
                                                    onClick={() =>
                                                        handleRotatePassword(
                                                            u.ulid,
                                                            u.username,
                                                        )
                                                    }
                                                >
                                                    <KeyRound className="mr-1.5 size-3" />
                                                    Reset &amp; Show Password
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    className="h-7 text-xs text-muted-foreground hover:text-destructive"
                                                    onClick={() =>
                                                        handleRevokeUser(u)
                                                    }
                                                    title={`Revoke ${u.username} access from ${db.name}`}
                                                >
                                                    <UserMinus className="mr-1 size-3" />
                                                    Revoke
                                                </Button>
                                            </div>
                                        ) : null}
                                    </div>
                                ))}
                            </div>
                        )}

                        {canManage ? (
                            <div className="mt-3 space-y-3">
                                {engineUsers.filter(
                                    (u) => !u.databases.includes(db.ulid),
                                ).length > 0 ? (
                                    <div className="flex flex-wrap items-center gap-2 text-xs">
                                        <span className="text-muted-foreground">
                                            Grant existing user:
                                        </span>
                                        {engineUsers
                                            .filter(
                                                (u) =>
                                                    !u.databases.includes(
                                                        db.ulid,
                                                    ),
                                            )
                                            .map((u) => (
                                                <Button
                                                    key={u.ulid}
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7 font-mono text-xs"
                                                    onClick={() =>
                                                        handleGrantExisting(u)
                                                    }
                                                >
                                                    + Grant {u.username}
                                                </Button>
                                            ))}
                                    </div>
                                ) : null}

                                <form
                                    onSubmit={handleCreateUser}
                                    className="flex flex-wrap items-end gap-2"
                                >
                                    <div className="min-w-[200px] flex-1 space-y-1">
                                        <Label
                                            htmlFor="connect-new-user"
                                            className="text-xs"
                                        >
                                            Create &amp; grant new{' '}
                                            {db.engineLabel} user
                                        </Label>
                                        <Input
                                            id="connect-new-user"
                                            value={newUsername}
                                            onChange={(e) =>
                                                setNewUsername(e.target.value)
                                            }
                                            placeholder={`${db.name}_user`}
                                            className="h-8 font-mono text-xs"
                                        />
                                    </div>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        className="h-8"
                                        disabled={
                                            creatingUser ||
                                            newUsername.trim() === ''
                                        }
                                    >
                                        {creatingUser
                                            ? 'Creating…'
                                            : 'Create & Grant User'}
                                    </Button>
                                </form>
                                <InputError
                                    message={errors.username ?? errors.password}
                                />
                            </div>
                        ) : null}
                    </section>

                    {/* 3. ONE-CLICK LINK TO APPLICATION ON THIS SERVER */}
                    {canManage ? (
                        <section className="rounded-lg border bg-card p-4">
                            <h3 className="flex items-center gap-2 text-sm font-semibold">
                                <Link2 className="size-4 text-primary" />
                                2. Link to an Application on {db.serverName}
                            </h3>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Automatically writes{' '}
                                <code className="font-mono">DB_CONNECTION</code>
                                , <code className="font-mono">DB_HOST</code>,{' '}
                                <code className="font-mono">DB_PORT</code>,{' '}
                                <code className="font-mono">DB_DATABASE</code>,{' '}
                                <code className="font-mono">DB_USERNAME</code>,{' '}
                                <code className="font-mono">DB_PASSWORD</code>,
                                and{' '}
                                <code className="font-mono">DATABASE_URL</code>{' '}
                                into your app&apos;s production environment.
                            </p>

                            {connectedApps.length > 0 ? (
                                <div className="mt-2.5 flex flex-wrap items-center gap-2">
                                    <span className="text-xs font-medium text-muted-foreground">
                                        Connected:
                                    </span>
                                    {connectedApps.map((app) => (
                                        <span
                                            key={app.ulid}
                                            className="inline-flex items-center gap-1.5 rounded-md border border-primary/30 bg-primary/10 px-2 py-1 text-xs font-medium text-primary"
                                        >
                                            <Link
                                                href={`/apps/${app.ulid}`}
                                                className="inline-flex items-center gap-1 hover:underline"
                                            >
                                                <Link2 className="size-3" />
                                                {app.name}
                                            </Link>
                                            <button
                                                type="button"
                                                disabled={
                                                    disconnectingAppUlid ===
                                                    app.ulid
                                                }
                                                onClick={() =>
                                                    handleDisconnectApp(
                                                        app.ulid,
                                                    )
                                                }
                                                className="ml-0.5 rounded p-0.5 text-muted-foreground transition-colors hover:bg-destructive/15 hover:text-destructive"
                                                title={`Disconnect ${app.name}`}
                                                aria-label={`Disconnect ${app.name}`}
                                            >
                                                <Unlink className="size-3" />
                                            </button>
                                        </span>
                                    ))}
                                </div>
                            ) : null}

                            {serverApps.length === 0 ? (
                                <p className="mt-2.5 text-xs text-muted-foreground">
                                    No custom Git applications on{' '}
                                    {db.serverName} yet.{' '}
                                    <Link
                                        href="/apps/create"
                                        className="font-medium text-primary hover:underline"
                                    >
                                        Deploy an app on {db.serverName} →
                                    </Link>
                                </p>
                            ) : (
                                <form
                                    onSubmit={handleLinkApp}
                                    className="mt-3 flex flex-wrap items-end gap-2"
                                >
                                    <div className="min-w-[180px] flex-1 space-y-1">
                                        <Label
                                            htmlFor="connect-app-select"
                                            className="text-xs"
                                        >
                                            Application
                                        </Label>
                                        <select
                                            id="connect-app-select"
                                            value={selectedApp}
                                            onChange={(e) =>
                                                setSelectedApp(e.target.value)
                                            }
                                            className="flex h-8 w-full rounded-md border border-input bg-background px-2.5 text-xs"
                                        >
                                            {serverApps.map((a) => (
                                                <option
                                                    key={a.ulid}
                                                    value={a.ulid}
                                                >
                                                    {a.name} ({a.typeLabel})
                                                    {connectedAppUlids.has(
                                                        a.ulid,
                                                    )
                                                        ? ' — connected'
                                                        : ''}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="min-w-[160px] space-y-1">
                                        <Label
                                            htmlFor="connect-user-select"
                                            className="text-xs"
                                        >
                                            DB User
                                        </Label>
                                        <select
                                            id="connect-user-select"
                                            value={selectedUserUlid}
                                            onChange={(e) =>
                                                setSelectedUserUlid(
                                                    e.target.value,
                                                )
                                            }
                                            className="flex h-8 w-full rounded-md border border-input bg-background px-2.5 font-mono text-xs"
                                        >
                                            <option value="">
                                                Auto-create new user
                                            </option>
                                            {engineUsers.map((u) => (
                                                <option
                                                    key={u.ulid}
                                                    value={u.ulid}
                                                >
                                                    {u.username}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    {selectedUserUlid === '' ? (
                                        <div className="min-w-[150px] space-y-1">
                                            <Label
                                                htmlFor="connect-link-username"
                                                className="text-xs"
                                            >
                                                New username (optional)
                                            </Label>
                                            <Input
                                                id="connect-link-username"
                                                value={linkNewUsername}
                                                onChange={(e) =>
                                                    setLinkNewUsername(
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="auto"
                                                className="h-8 font-mono text-xs"
                                            />
                                        </div>
                                    ) : null}
                                    <Button
                                        type="submit"
                                        size="sm"
                                        className="h-8"
                                        disabled={linkingApp || !selectedApp}
                                    >
                                        {linkingApp
                                            ? 'Connecting…'
                                            : isSelectedAppConnected
                                              ? 'Re-link App'
                                              : 'Connect App'}
                                    </Button>
                                </form>
                            )}
                            <InputError message={errors.application_ulid} />
                        </section>
                    ) : null}

                    {/* 4. CONNECTION STRINGS & SSH TUNNEL */}
                    <section className="space-y-3 rounded-lg border bg-card p-4">
                        <h3 className="flex items-center gap-2 text-sm font-semibold">
                            <Terminal className="size-4 text-primary" />
                            3. Connection Details (.env &amp; SSH Tunnel)
                        </h3>

                        <div className="space-y-1.5">
                            <div className="flex items-center justify-between text-xs">
                                <span className="font-medium text-muted-foreground">
                                    Server App Environment (.env on{' '}
                                    {db.serverName})
                                </span>
                                <button
                                    type="button"
                                    onClick={() => copy(envSnippet)}
                                    className="inline-flex items-center gap-1 font-medium text-primary hover:underline"
                                >
                                    {copied === envSnippet ? (
                                        <Check className="size-3.5 text-live" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                    {copied === envSnippet
                                        ? 'Copied'
                                        : 'Copy .env'}
                                </button>
                            </div>
                            <pre className="overflow-x-auto rounded-md border bg-muted/40 p-3 font-mono text-xs leading-relaxed">
                                {envSnippet}
                            </pre>
                        </div>

                        <div className="space-y-1.5">
                            <div className="flex items-center justify-between text-xs">
                                <span className="font-medium text-muted-foreground">
                                    Connection URI
                                </span>
                                <button
                                    type="button"
                                    onClick={() => copy(connectionUri)}
                                    className="inline-flex items-center gap-1 font-medium text-primary hover:underline"
                                >
                                    {copied === connectionUri ? (
                                        <Check className="size-3.5 text-live" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                    {copied === connectionUri
                                        ? 'Copied'
                                        : 'Copy URI'}
                                </button>
                            </div>
                            <code className="block truncate rounded-md border bg-muted/40 px-3 py-2 font-mono text-xs">
                                {connectionUri}
                            </code>
                        </div>

                        {db.serverIpv4 && sshTunnelCmd ? (
                            <div className="space-y-2 border-t pt-3">
                                <div className="flex items-center justify-between text-xs">
                                    <span className="font-medium text-foreground">
                                        Remote Access from Your Computer (SSH
                                        Tunnel to {db.serverIpv4})
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => copy(sshTunnelCmd)}
                                        className="inline-flex items-center gap-1 font-medium text-primary hover:underline"
                                    >
                                        {copied === sshTunnelCmd ? (
                                            <Check className="size-3.5 text-live" />
                                        ) : (
                                            <Copy className="size-3.5" />
                                        )}
                                        {copied === sshTunnelCmd
                                            ? 'Copied'
                                            : 'Copy Tunnel Command'}
                                    </button>
                                </div>
                                <code className="block overflow-x-auto rounded-md border bg-muted/40 px-3 py-2 font-mono text-xs">
                                    {sshTunnelCmd}
                                </code>
                                <p className="text-[11px] leading-relaxed text-muted-foreground">
                                    For{' '}
                                    <strong>
                                        TablePlus / DBeaver / MySQL Workbench
                                    </strong>{' '}
                                    (Over SSH mode): SSH Host{' '}
                                    <code className="font-mono">
                                        {db.serverIpv4}
                                    </code>{' '}
                                    · SSH Port{' '}
                                    <code className="font-mono">{sshPort}</code>{' '}
                                    · SSH User{' '}
                                    <code className="font-mono">root</code> · DB
                                    Host{' '}
                                    <code className="font-mono">127.0.0.1</code>{' '}
                                    · DB Port{' '}
                                    <code className="font-mono">{db.port}</code>{' '}
                                    · Database{' '}
                                    <code className="font-mono">{db.name}</code>
                                    .
                                </p>
                            </div>
                        ) : null}
                    </section>
                    {/* 5. BACKUP & EXPORT */}
                    <section className="space-y-3 rounded-lg border bg-card p-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h3 className="flex items-center gap-2 text-sm font-semibold">
                                    <Archive className="size-4 text-primary" />
                                    4. Backup &amp; Export
                                </h3>
                                <p className="mt-0.5 text-xs text-muted-foreground">
                                    Create a compressed SQL dump on{' '}
                                    {db.serverName} or copy a one-liner to
                                    export locally.
                                </p>
                            </div>
                            {canManage ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={backingUp}
                                    onClick={() => void handleBackup()}
                                >
                                    <Archive
                                        className={`mr-1.5 size-3.5 ${backingUp ? 'animate-pulse' : ''}`}
                                    />
                                    {backingUp ? 'Backing up…' : 'Backup Now'}
                                </Button>
                            ) : null}
                        </div>

                        {backupResult ? (
                            <div
                                className={`rounded-md border px-3 py-2 text-xs ${
                                    backupResult.ok
                                        ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-800 dark:text-emerald-300'
                                        : 'border-destructive/40 bg-destructive/10 text-destructive'
                                }`}
                            >
                                <div className="font-medium">
                                    {backupResult.message}
                                    {backupResult.ok &&
                                    typeof backupResult.bytes === 'number'
                                        ? ` (${(backupResult.bytes / 1024).toFixed(1)} KB)`
                                        : ''}
                                </div>
                                {scpBackupCmd ? (
                                    <div className="mt-1.5 flex items-center gap-2">
                                        <code className="min-w-0 flex-1 truncate rounded border bg-card px-2 py-1 font-mono text-[11px] text-foreground">
                                            {scpBackupCmd}
                                        </code>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-6 px-2 text-[11px]"
                                            onClick={() => copy(scpBackupCmd)}
                                        >
                                            {copied === scpBackupCmd ? (
                                                <Check className="mr-1 size-3 text-live" />
                                            ) : (
                                                <Copy className="mr-1 size-3" />
                                            )}
                                            {copied === scpBackupCmd
                                                ? 'Copied'
                                                : 'Copy SCP'}
                                        </Button>
                                    </div>
                                ) : null}
                            </div>
                        ) : null}

                        <div className="space-y-1.5">
                            <div className="flex items-center justify-between text-xs">
                                <span className="font-medium text-muted-foreground">
                                    {sshDumpCmd
                                        ? 'Export via SSH to your computer'
                                        : 'Server Dump Command'}
                                </span>
                                <button
                                    type="button"
                                    onClick={() =>
                                        copy(sshDumpCmd ?? localDumpCmd)
                                    }
                                    className="inline-flex items-center gap-1 font-medium text-primary hover:underline"
                                >
                                    {copied === (sshDumpCmd ?? localDumpCmd) ? (
                                        <Check className="size-3.5 text-live" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                    {copied === (sshDumpCmd ?? localDumpCmd)
                                        ? 'Copied'
                                        : 'Copy Dump Command'}
                                </button>
                            </div>
                            <code className="block overflow-x-auto rounded-md border bg-muted/40 px-3 py-2 font-mono text-xs">
                                {sshDumpCmd ?? localDumpCmd}
                            </code>
                        </div>
                    </section>
                </div>
            </DialogContent>
        </Dialog>
    );
}
