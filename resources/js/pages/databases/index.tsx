import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import {
    Check,
    CheckCircle2,
    Copy,
    Database,
    KeyRound,
    Link2,
    Plug,
    RefreshCw,
    Server as ServerIcon,
    Trash2,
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
import {
    type ConnectableDatabase,
    type ConnectionCheckResult,
    DatabaseConnectDialog,
    type ServerAppOption,
    verifyDatabaseOnServer,
} from '@/components/upentra/database-connect-dialog';
import { EmptyState } from '@/components/upentra/empty-state';
import { useClipboard } from '@/hooks/use-clipboard';
import type {
    DatabaseUserRow,
    OneTimePassword,
    TeamDatabaseRow,
} from '@/types/operate';

type ReadyServerOption = {
    ulid: string;
    name: string;
    ipv4?: string | null;
    sshPort?: number;
    postgresInstalled: boolean;
    users?: DatabaseUserRow[];
    apps?: ServerAppOption[];
};

export default function DatabasesIndex({
    databases,
    servers = [],
}: {
    databases: TeamDatabaseRow[];
    servers?: ReadyServerOption[];
}) {
    const page = usePage();
    const pageErrors = page.props.errors as Record<string, string | undefined>;
    const flashedPassword = (
        page.flash as { databasePassword?: OneTimePassword } | undefined
    )?.databasePassword;
    const [dbPassword, setDbPassword] = useState<OneTimePassword | null>(
        flashedPassword ?? null,
    );
    useEffect(() => {
        if (flashedPassword) {
            setDbPassword(flashedPassword);
        }
    }, [flashedPassword]);

    const [copied, copy] = useClipboard();
    const [selectedServer, setSelectedServer] = useState<string>(
        servers[0]?.ulid ?? '',
    );
    const activeServer = servers.find((s) => s.ulid === selectedServer);

    const [connectTargetUlid, setConnectTargetUlid] = useState<string | null>(
        null,
    );
    const [testingUlid, setTestingUlid] = useState<string | null>(null);
    const [checks, setChecks] = useState<Record<string, ConnectionCheckResult>>(
        {},
    );
    const [deleteTarget, setDeleteTarget] = useState<TeamDatabaseRow | null>(
        null,
    );
    const [deleteConfirm, setDeleteConfirm] = useState('');
    const [deleting, setDeleting] = useState(false);

    const submitDelete = (e: FormEvent) => {
        e.preventDefault();
        if (!deleteTarget || deleteConfirm !== deleteTarget.name) {
            return;
        }
        setDeleting(true);
        router.delete(
            `/servers/${deleteTarget.serverUlid}/databases/${deleteTarget.ulid}`,
            {
                data: { confirm: deleteConfirm },
                preserveScroll: true,
                onSuccess: () => {
                    setDeleteTarget(null);
                    setDeleteConfirm('');
                },
                onFinish: () => setDeleting(false),
            },
        );
    };

    const connectDb: ConnectableDatabase | null =
        databases.find((d) => d.ulid === connectTargetUlid) ?? null;
    const connectServer = connectDb
        ? servers.find((s) => s.ulid === connectDb.serverUlid)
        : undefined;

    const runRowTest = async (db: TeamDatabaseRow) => {
        setTestingUlid(db.ulid);
        const res = await verifyDatabaseOnServer(db.serverUlid, db.ulid);
        setChecks((prev) => ({ ...prev, [db.ulid]: res }));
        setTestingUlid(null);
    };

    return (
        <>
            <Head title="Databases" />
            <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col gap-6 p-6 lg:p-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-3xl font-bold tracking-tight">
                            Databases
                        </h1>
                        <p className="mt-1 max-w-3xl text-sm text-muted-foreground">
                            Managed MySQL 8 and PostgreSQL databases running on
                            your servers. Create databases, attach users, verify
                            live server connections, or link credentials
                            directly to your applications.
                        </p>
                    </div>
                </div>

                {dbPassword ? (
                    <div
                        role="status"
                        className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-500/40 bg-emerald-500/10 p-4"
                    >
                        <div className="space-y-1">
                            <div className="flex items-center gap-2 text-sm font-semibold text-emerald-800 dark:text-emerald-300">
                                <KeyRound className="size-4" />
                                Password for{' '}
                                <span className="font-mono">
                                    {dbPassword.username}
                                </span>
                            </div>
                            <p className="text-xs text-muted-foreground">
                                Copy this password now — it is only shown once.
                            </p>
                        </div>
                        <div className="flex items-center gap-2">
                            <code className="rounded-md border bg-card px-3 py-1.5 font-mono text-xs">
                                {dbPassword.password}
                            </code>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => copy(dbPassword.password)}
                            >
                                {copied === dbPassword.password ? (
                                    <Check className="mr-1.5 size-3.5 text-live" />
                                ) : (
                                    <Copy className="mr-1.5 size-3.5" />
                                )}
                                {copied === dbPassword.password
                                    ? 'Copied'
                                    : 'Copy'}
                            </Button>
                        </div>
                    </div>
                ) : null}

                {servers.length > 0 ? (
                    <Form
                        action={`/servers/${selectedServer}/databases`}
                        method="post"
                        className="flex flex-wrap items-end gap-3 rounded-xl border bg-card p-5 shadow-2xs"
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="min-w-[180px] space-y-1.5">
                                    <Label htmlFor="db_server">Server</Label>
                                    <select
                                        id="db_server"
                                        value={selectedServer}
                                        onChange={(e) =>
                                            setSelectedServer(e.target.value)
                                        }
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    >
                                        {servers.map((s) => (
                                            <option key={s.ulid} value={s.ulid}>
                                                {s.name}
                                                {s.ipv4 ? ` (${s.ipv4})` : ''}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div className="min-w-[150px] space-y-1.5">
                                    <Label htmlFor="engine">Engine</Label>
                                    <select
                                        id="engine"
                                        name="engine"
                                        defaultValue="mysql"
                                        className="flex h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                    >
                                        <option value="mysql">MySQL 8</option>
                                        {activeServer?.postgresInstalled ? (
                                            <option value="postgresql">
                                                PostgreSQL 16
                                            </option>
                                        ) : null}
                                    </select>
                                    <InputError message={errors.engine} />
                                </div>
                                <div className="min-w-[200px] flex-1 space-y-1.5">
                                    <Label htmlFor="name">Database name</Label>
                                    <Input
                                        id="name"
                                        name="name"
                                        placeholder="app_production"
                                        className="font-mono text-sm"
                                        required
                                    />
                                    <InputError message={errors.name} />
                                </div>
                                <Button type="submit" disabled={processing}>
                                    Create Database
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link
                                        href={`/servers/${selectedServer}?tab=databases`}
                                    >
                                        Manage Users &amp; PostgreSQL
                                    </Link>
                                </Button>
                            </>
                        )}
                    </Form>
                ) : null}

                {databases.length === 0 ? (
                    <EmptyState
                        title="No server databases created yet"
                        description={
                            servers.length > 0
                                ? 'Use the form above to create a MySQL or PostgreSQL database on your server, then click Connect to attach users or link an application.'
                                : 'Provision a server first, then create MySQL or PostgreSQL databases here for your custom apps.'
                        }
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card shadow-2xs">
                        <table className="w-full text-sm">
                            <thead className="border-b bg-muted/30 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 font-medium"
                                    >
                                        Database
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 font-medium"
                                    >
                                        Engine
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 font-medium"
                                    >
                                        Server
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 font-medium"
                                    >
                                        Server Endpoint
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 font-medium"
                                    >
                                        Connected Apps
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 font-medium"
                                    >
                                        Users
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-3 text-right font-medium"
                                    >
                                        Connection
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {databases.map((db) => {
                                    const check = checks[db.ulid];
                                    const isTesting = testingUlid === db.ulid;

                                    return (
                                        <tr
                                            key={db.ulid}
                                            className="transition-colors hover:bg-muted/20"
                                        >
                                            <td className="px-4 py-3.5">
                                                <div className="flex items-center gap-2">
                                                    <Database className="size-4 text-primary" />
                                                    <span className="font-mono font-semibold">
                                                        {db.name}
                                                    </span>
                                                </div>
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <span className="inline-flex items-center rounded-md border bg-muted/40 px-2 py-0.5 text-xs font-medium">
                                                    {db.engineLabel}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <Link
                                                    href={`/servers/${db.serverUlid}?tab=databases`}
                                                    className="inline-flex items-center gap-1.5 font-medium text-primary hover:underline"
                                                >
                                                    <ServerIcon className="size-3.5" />
                                                    {db.serverName}
                                                </Link>
                                                {db.serverIpv4 ? (
                                                    <div className="font-mono text-xs text-muted-foreground">
                                                        {db.serverIpv4}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="px-4 py-3.5">
                                                <div className="font-mono text-xs font-medium">
                                                    {db.host}:{db.port}{' '}
                                                    <span className="font-sans text-muted-foreground">
                                                        (internal)
                                                    </span>
                                                </div>
                                                {db.serverIpv4 ? (
                                                    <div className="mt-0.5 text-xs text-muted-foreground">
                                                        SSH tunnel via{' '}
                                                        <span className="font-mono">
                                                            {db.serverIpv4}:
                                                            {db.serverSshPort ??
                                                                22}
                                                        </span>
                                                    </div>
                                                ) : null}
                                                {check ? (
                                                    <div
                                                        className={`mt-1 inline-flex items-center gap-1 text-xs font-medium ${
                                                            check.connected
                                                                ? 'text-emerald-600 dark:text-emerald-400'
                                                                : 'text-destructive'
                                                        }`}
                                                    >
                                                        {check.connected ? (
                                                            <CheckCircle2 className="size-3.5" />
                                                        ) : (
                                                            <XCircle className="size-3.5" />
                                                        )}
                                                        {check.connected
                                                            ? `Online (v${check.engineVersion} · ${check.tables ?? 0} tables · ${check.sizeMb ?? '0.00'} MB)`
                                                            : check.message}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="px-4 py-3.5">
                                                {db.connectedApps &&
                                                db.connectedApps.length > 0 ? (
                                                    <div className="flex flex-col gap-1">
                                                        {db.connectedApps.map(
                                                            (app) => (
                                                                <div
                                                                    key={
                                                                        app.ulid
                                                                    }
                                                                    className="flex flex-col items-start gap-0.5"
                                                                >
                                                                    <Link
                                                                        href={`/apps/${app.ulid}`}
                                                                        className="inline-flex items-center gap-1 rounded-md border border-primary/30 bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary transition-colors hover:bg-primary/20"
                                                                    >
                                                                        <Link2 className="size-3" />
                                                                        {
                                                                            app.name
                                                                        }
                                                                    </Link>
                                                                    {app.url ? (
                                                                        <a
                                                                            href={
                                                                                app.url
                                                                            }
                                                                            target="_blank"
                                                                            rel="noreferrer"
                                                                            className="font-mono text-[11px] text-muted-foreground hover:text-primary hover:underline"
                                                                        >
                                                                            {app.domain ??
                                                                                app.url.replace(
                                                                                    /^https?:\/\//,
                                                                                    '',
                                                                                )}
                                                                        </a>
                                                                    ) : null}
                                                                </div>
                                                            ),
                                                        )}
                                                    </div>
                                                ) : (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setConnectTargetUlid(
                                                                db.ulid,
                                                            )
                                                        }
                                                        className="text-xs text-muted-foreground hover:text-primary hover:underline"
                                                    >
                                                        Not linked · Link app
                                                    </button>
                                                )}
                                            </td>
                                            <td className="px-4 py-3.5">
                                                {db.users.length > 0 ? (
                                                    <div className="flex flex-wrap gap-1">
                                                        {db.users.map((u) => (
                                                            <span
                                                                key={u}
                                                                className="rounded border bg-muted/40 px-2 py-0.5 font-mono text-xs"
                                                            >
                                                                {u}
                                                            </span>
                                                        ))}
                                                    </div>
                                                ) : (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setConnectTargetUlid(
                                                                db.ulid,
                                                            )
                                                        }
                                                        className="text-xs font-medium text-amber-600 hover:underline dark:text-amber-400"
                                                    >
                                                        No user · + Create user
                                                    </button>
                                                )}
                                            </td>
                                            <td className="px-4 py-3.5 text-right">
                                                <div className="inline-flex items-center gap-2">
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={isTesting}
                                                        onClick={() =>
                                                            void runRowTest(db)
                                                        }
                                                    >
                                                        <RefreshCw
                                                            className={`mr-1.5 size-3.5 ${isTesting ? 'animate-spin' : ''}`}
                                                        />
                                                        {isTesting
                                                            ? 'Testing…'
                                                            : 'Test'}
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        onClick={() =>
                                                            setConnectTargetUlid(
                                                                db.ulid,
                                                            )
                                                        }
                                                    >
                                                        <Plug className="mr-1.5 size-3.5" />
                                                        Connect
                                                    </Button>
                                                    {db.canManage ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="ghost"
                                                            className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                                            aria-label={`Delete ${db.name}`}
                                                            onClick={() => {
                                                                setDeleteConfirm(
                                                                    '',
                                                                );
                                                                setDeleteTarget(
                                                                    db,
                                                                );
                                                            }}
                                                        >
                                                            <Trash2 className="size-4" />
                                                        </Button>
                                                    ) : null}
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            <DatabaseConnectDialog
                open={connectDb !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setConnectTargetUlid(null);
                    }
                }}
                db={connectDb}
                serverUsers={connectServer?.users ?? []}
                serverApps={connectServer?.apps ?? []}
                canManage={Boolean(connectDb?.canManage ?? connectServer)}
                password={dbPassword}
                initialCheck={
                    connectDb ? (checks[connectDb.ulid] ?? null) : null
                }
                onCheckResult={(ulid, res) =>
                    setChecks((prev) => ({ ...prev, [ulid]: res }))
                }
            />

            <Dialog
                open={deleteTarget !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleteTarget(null);
                        setDeleteConfirm('');
                    }
                }}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="text-destructive">
                            Delete database{' '}
                            <span className="font-mono">
                                {deleteTarget?.name}
                            </span>
                        </DialogTitle>
                        <DialogDescription>
                            This permanently drops{' '}
                            <code className="font-mono">
                                {deleteTarget?.name}
                            </code>{' '}
                            and all of its data on {deleteTarget?.serverName}.
                            Type the database name to confirm.
                        </DialogDescription>
                    </DialogHeader>
                    <form
                        onSubmit={submitDelete}
                        className="flex flex-col gap-4"
                    >
                        <div className="space-y-2">
                            <Label htmlFor="confirm-db-delete">
                                Type{' '}
                                <span className="font-mono font-semibold">
                                    {deleteTarget?.name}
                                </span>{' '}
                                to confirm
                            </Label>
                            <Input
                                id="confirm-db-delete"
                                value={deleteConfirm}
                                onChange={(e) =>
                                    setDeleteConfirm(e.target.value)
                                }
                                placeholder={deleteTarget?.name}
                                className="font-mono text-sm"
                                autoComplete="off"
                            />
                            <InputError message={pageErrors.confirm} />
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setDeleteTarget(null)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={
                                    deleting ||
                                    deleteConfirm !== deleteTarget?.name
                                }
                            >
                                {deleting ? 'Deleting…' : 'Delete Database'}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
