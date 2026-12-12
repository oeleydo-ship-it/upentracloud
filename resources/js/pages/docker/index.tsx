import { Head, Link } from '@inertiajs/react';
import { Container, Server } from 'lucide-react';

type DockerServer = {
    ulid: string;
    name: string;
    ipv4: string | null;
    status: string;
    url: string;
};

export default function Docker({ servers }: { servers: DockerServer[] }) {
    return (
        <>
            <Head title="Docker" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Docker
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Containers, images, volumes and disk use on each
                        server with Docker Engine.
                    </p>
                </div>

                {servers.length === 0 ? (
                    <div className="rounded-xl border bg-card p-6 text-sm text-muted-foreground shadow-2xs">
                        No server has Docker yet. Open a server, go to Tools,
                        then Docker, and choose Install Docker.
                    </div>
                ) : (
                    <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {servers.map((server) => (
                            <li key={server.ulid}>
                                <Link
                                    href={server.url}
                                    className="flex items-center gap-3 rounded-xl border bg-card p-4 shadow-2xs transition-colors hover:bg-accent"
                                >
                                    <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-[#1d63ed]/10 text-[#1d63ed]">
                                        <Container className="size-4" />
                                    </span>
                                    <span className="min-w-0">
                                        <span className="block truncate text-sm font-medium">
                                            {server.name}
                                        </span>
                                        <span className="flex items-center gap-1 text-xs text-muted-foreground">
                                            <Server className="size-3" />
                                            {server.ipv4 ?? 'No address yet'}
                                        </span>
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
