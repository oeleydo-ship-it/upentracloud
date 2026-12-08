import { router } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

type Props = {
    serverUlid: string;
    sshPort: number;
    sshdPorts?: number[] | null;
    canManage: boolean;
};

/** The port Upentra uses for SSH, editable by server managers, with a warning when sshd reports another one. */
export function SshPortSetting({
    serverUlid,
    sshPort,
    sshdPorts,
    canManage,
}: Props) {
    const [editing, setEditing] = useState(false);
    const [value, setValue] = useState(String(sshPort));
    const [error, setError] = useState<string | undefined>();
    const [saving, setSaving] = useState(false);
    const mismatch =
        sshdPorts && sshdPorts.length > 0 && !sshdPorts.includes(sshPort);

    const save = (e: FormEvent) => {
        e.preventDefault();
        setSaving(true);
        router.patch(
            `/servers/${serverUlid}/ssh-port`,
            { ssh_port: Number(value) },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setEditing(false);
                    setError(undefined);
                },
                onError: (errors) => setError(errors.ssh_port),
                onFinish: () => setSaving(false),
            },
        );
    };

    if (editing) {
        return (
            <form onSubmit={save} className="flex flex-col gap-1">
                <div className="flex items-center gap-1.5">
                    <Input
                        aria-label="SSH port"
                        type="number"
                        min={1}
                        max={65535}
                        value={value}
                        onChange={(e) => setValue(e.target.value)}
                        className="h-7 w-24 font-mono text-xs"
                        autoFocus
                    />
                    <Button type="submit" size="sm" disabled={saving}>
                        Save
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() => {
                            setEditing(false);
                            setValue(String(sshPort));
                            setError(undefined);
                        }}
                    >
                        Cancel
                    </Button>
                </div>
                <InputError message={error} />
            </form>
        );
    }

    return (
        <div className="flex flex-col gap-1">
            <div className="flex items-center gap-2">
                <span className="font-mono">{sshPort}</span>
                {canManage ? (
                    <button
                        type="button"
                        className="text-xs text-primary hover:underline"
                        onClick={() => setEditing(true)}
                    >
                        Change
                    </button>
                ) : null}
            </div>
            {mismatch ? (
                <p className="text-xs text-halt">
                    The server says SSH listens on port {sshdPorts.join(', ')}.
                    Deploys and the terminal can't connect until this matches.
                </p>
            ) : null}
        </div>
    );
}
