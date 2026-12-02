import { Github } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';

/**
 * "Continue with GitHub", shown only when a super admin turned it on. `divider` adds the
 * "Or continue with email" line; leave it off when a passkey button below already has one.
 */
export default function GitHubSignIn({
    label,
    divider = true,
}: {
    label: string;
    divider?: boolean;
}) {
    return (
        <div className={divider ? '' : 'mb-2'}>
            <Button asChild variant="outline" className="w-full">
                <a href="/auth/github/login" data-test="github-sign-in">
                    <Github className="h-4 w-4" aria-hidden />
                    {label}
                </a>
            </Button>

            {divider ? (
                <div className="relative my-6">
                    <div className="absolute inset-0 flex items-center">
                        <Separator className="w-full" />
                    </div>
                    <div className="relative flex justify-center text-xs">
                        <span className="bg-background px-2 text-muted-foreground">
                            Or continue with email
                        </span>
                    </div>
                </div>
            ) : null}
        </div>
    );
}

/** PasskeyVerify draws its own divider only where the browser supports passkeys. */
export function passkeysSupported(): boolean {
    return typeof window !== 'undefined' && 'PublicKeyCredential' in window;
}
