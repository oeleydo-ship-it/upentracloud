import { router, usePage } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { jsonRequest } from '@/lib/json-request';
import { confirmIdentity, registerStepUp } from '@/lib/step-up';
import type { User } from '@/types';

type PendingVisit = Parameters<typeof router.visit>[1] & { url: URL };

/**
 * Mounts the "Confirm it's you" dialog for the signed-in app. JSON requests open it through
 * `jsonRequest`; Inertia form submits that come back with a `confirm_identity` error open it
 * here, and the same submit is sent again once confirmed.
 */
export function StepUpProvider({ children }: { children: ReactNode }) {
    const [open, setOpen] = useState(false);
    const [useCode, setUseCode] = useState(false);
    const [value, setValue] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const resolver = useRef<((ok: boolean) => void) | null>(null);
    const lastVisit = useRef<PendingVisit | null>(null);
    const { auth } = usePage<{ auth: { user: User } }>().props;
    const hasTwoFactor = Boolean(auth.user.two_factor_confirmed_at);

    useEffect(() => {
        registerStepUp(
            () =>
                new Promise<boolean>((resolve) => {
                    resolver.current?.(false);
                    resolver.current = resolve;
                    setValue('');
                    setError(null);
                    setOpen(true);
                }),
        );

        const offStart = router.on('start', (event) => {
            const visit = event.detail.visit as unknown as PendingVisit;
            if (visit.method !== 'get') {
                lastVisit.current = visit;
            }
        });
        const offError = router.on('error', (event) => {
            const visit = lastVisit.current;
            if (!event.detail.errors.confirm_identity || !visit) {
                return;
            }
            void confirmIdentity().then((ok) => {
                if (ok) {
                    router.visit(visit.url.href, visit);
                }
            });
        });

        return () => {
            registerStepUp(null);
            offStart();
            offError();
        };
    }, []);

    const finish = (ok: boolean) => {
        resolver.current?.(ok);
        resolver.current = null;
        setOpen(false);
    };

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setError(null);
        try {
            await jsonRequest(
                'POST',
                '/user/confirm-identity',
                useCode ? { code: value } : { password: value },
            );
            finish(true);
        } catch (err) {
            setError((err as Error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            {children}
            <Dialog open={open} onOpenChange={(next) => !next && finish(false)}>
                <DialogContent>
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>Confirm it’s you</DialogTitle>
                            <DialogDescription>
                                You’re about to use a tool with root access.{' '}
                                {useCode
                                    ? 'Enter the code from your authenticator app to continue.'
                                    : 'Enter your password to continue.'}
                            </DialogDescription>
                        </DialogHeader>

                        <div className="space-y-2">
                            <Label htmlFor="step-up-value">
                                {useCode ? 'Authentication code' : 'Password'}
                            </Label>
                            {useCode ? (
                                <Input
                                    id="step-up-value"
                                    inputMode="numeric"
                                    autoComplete="one-time-code"
                                    maxLength={6}
                                    value={value}
                                    onChange={(e) => setValue(e.target.value)}
                                    autoFocus
                                />
                            ) : (
                                <PasswordInput
                                    id="step-up-value"
                                    autoComplete="current-password"
                                    value={value}
                                    onChange={(e) => setValue(e.target.value)}
                                    autoFocus
                                />
                            )}
                            <InputError message={error ?? undefined} />
                            {hasTwoFactor ? (
                                <button
                                    type="button"
                                    className="text-sm text-muted-foreground underline underline-offset-4"
                                    onClick={() => {
                                        setUseCode(!useCode);
                                        setValue('');
                                        setError(null);
                                    }}
                                >
                                    {useCode
                                        ? 'Use your password instead'
                                        : 'Use an authentication code instead'}
                                </button>
                            ) : null}
                        </div>

                        <p className="text-xs text-muted-foreground">
                            Signed in with GitHub and never set a password? Sign
                            out, then use “Forgot your password?” on the sign-in
                            page to set one.
                        </p>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => finish(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={busy || value === ''}
                            >
                                Confirm
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
