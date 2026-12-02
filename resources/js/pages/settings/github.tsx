import { Head, router } from '@inertiajs/react';
import { Github } from 'lucide-react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';

type Connection = { username: string; connectedAt: string | null } | null;

export default function GitHubSettings({
    github,
    available = true,
}: {
    github: Connection;
    available?: boolean;
}) {
    return (
        <>
            <Head title="GitHub" />
            <h1 className="sr-only">GitHub</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="GitHub"
                    description="Connect GitHub to pick repositories when you create an app. Upentra adds a read-only deploy key and a push webhook to each repository you deploy."
                />

                {github ? (
                    <div className="flex items-center justify-between gap-4 rounded-lg border p-4">
                        <div className="flex items-center gap-3">
                            <Github className="size-5" aria-hidden />
                            <div>
                                <p className="font-medium">
                                    Connected as {github.username}
                                </p>
                                {github.connectedAt ? (
                                    <p className="text-sm text-muted-foreground">
                                        Since{' '}
                                        {new Date(
                                            github.connectedAt,
                                        ).toLocaleDateString()}
                                    </p>
                                ) : null}
                            </div>
                        </div>
                        <Button
                            variant="outline"
                            onClick={() => router.delete('/settings/github')}
                        >
                            Disconnect
                        </Button>
                    </div>
                ) : !available ? (
                    <p className="rounded-lg border border-dashed p-4 text-sm text-muted-foreground">
                        GitHub isn&apos;t set up on this platform yet. An
                        administrator adds it in Admin → Settings → GitHub.
                    </p>
                ) : (
                    <Button asChild>
                        {/* A full page visit: GitHub's sign-in page can't load inside an Inertia request. */}
                        <a href="/auth/github">
                            <Github aria-hidden />
                            Connect GitHub
                        </a>
                    </Button>
                )}
            </div>
        </>
    );
}
