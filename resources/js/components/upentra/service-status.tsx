import { RotateCw } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { StatusDot } from '@/components/upentra/status-dot';
import type { ServiceState } from '@/types/operate';

const NAMES: Record<string, string> = {
    nginx: 'Nginx',
    'php8.4-fpm': 'PHP 8.4',
    mysql: 'MySQL',
    'redis-server': 'Redis',
    supervisor: 'Supervisor',
    postgresql: 'PostgreSQL',
};

const RESTART_KEY: Record<string, string> = {
    nginx: 'nginx',
    'php8.4-fpm': 'php',
    mysql: 'mysql',
    'redis-server': 'redis',
    supervisor: 'supervisor',
};

const ORDER = Object.keys(NAMES);

export function ServiceStatus({
    services,
    canUpdateAgent,
    onUpdateAgent,
    canManage = false,
    onRestartService,
}: {
    services: Record<string, ServiceState> | null;
    canUpdateAgent: boolean;
    onUpdateAgent: () => void;
    canManage?: boolean;
    onRestartService?: (serviceKey: string) => void;
}) {
    return (
        <section aria-labelledby="services" className="flex flex-col gap-3">
            <h2 id="services" className="text-base font-semibold">
                Services
            </h2>
            {services === null ? (
                <div className="flex flex-wrap items-center gap-3 text-sm text-muted-foreground">
                    <span>
                        This server's agent doesn't report services yet.
                    </span>
                    {canUpdateAgent ? (
                        <button
                            type="button"
                            onClick={onUpdateAgent}
                            className="underline hover:text-foreground"
                        >
                            Update agent
                        </button>
                    ) : null}
                </div>
            ) : (
                <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {ORDER.filter((name) => name in services).map((name) => {
                        const state = services[name];
                        const label =
                            state === 'active'
                                ? 'Running'
                                : state === 'failed'
                                  ? 'Failed'
                                  : state === 'inactive'
                                    ? 'Stopped'
                                    : 'Unknown';
                        const restartKey = RESTART_KEY[name];

                        return (
                            <li
                                key={name}
                                className="flex items-center justify-between gap-3 rounded-lg border bg-card px-4 py-3 text-sm"
                            >
                                <div className="flex flex-col gap-1">
                                    <span className="font-medium">
                                        {NAMES[name]}
                                    </span>
                                    <StatusDot
                                        status={
                                            state === 'active'
                                                ? 'ready'
                                                : state === 'failed'
                                                  ? 'failed'
                                                  : 'pending'
                                        }
                                        label={label}
                                    />
                                </div>
                                {canManage &&
                                restartKey &&
                                onRestartService ? (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={() =>
                                            onRestartService(restartKey)
                                        }
                                        title={`Restart ${NAMES[name]}`}
                                    >
                                        <RotateCw className="mr-1 size-3.5" />
                                        Restart
                                    </Button>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
