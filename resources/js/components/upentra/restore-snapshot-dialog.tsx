import { useForm } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Props = {
    snapshot: {
        ulid: string;
        name: string;
        serverName: string;
        createdAt: string;
    };
    /** Cloud snapshots replace the whole disk; custom-server archives only restore files. */
    wholeDisk: boolean;
};

export function RestoreSnapshotDialog({ snapshot, wholeDisk }: Props) {
    const [open, setOpen] = useState(false);
    const form = useForm({ confirm: '' });
    const taken = new Date(snapshot.createdAt).toLocaleString();

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(`/backups/snapshots/${snapshot.ulid}/restore`, {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);

                if (!next) {
                    form.reset();
                    form.clearErrors();
                }
            }}
        >
            <DialogTrigger asChild>
                <Button type="button" variant="outline" size="sm">
                    <RotateCcw className="size-4" />
                    Restore
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            Restore {snapshot.serverName} from {snapshot.name}?
                        </DialogTitle>
                        <DialogDescription>
                            {wholeDisk
                                ? `The server's whole disk is replaced with the copy taken on ${taken}. Files, databases and apps changed after that are lost, and the server restarts.`
                                : `Nginx settings and app files are put back to the copy taken on ${taken}, replacing the current ones. SSH settings stay as they are, and databases aren't part of this backup.`}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor={`confirm-${snapshot.ulid}`}>
                            Type{' '}
                            <span className="font-mono">
                                {snapshot.serverName}
                            </span>{' '}
                            to confirm
                        </Label>
                        <Input
                            id={`confirm-${snapshot.ulid}`}
                            value={form.data.confirm}
                            onChange={(e) =>
                                form.setData('confirm', e.target.value)
                            }
                            autoComplete="off"
                            autoFocus
                        />
                        <InputError message={form.errors.confirm} />
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => setOpen(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={
                                form.processing ||
                                form.data.confirm !== snapshot.serverName
                            }
                        >
                            Restore server
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
