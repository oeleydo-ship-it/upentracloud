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

const ORDER = Object.keys(NAMES);

export function ServiceStatus({
    services,
    canUpdateAgent,
    onUpdateAgent,
}: {
    services: Record<string, ServiceState> | null;
    canUpdateAgent: boolean;
    onUpdateAgent: () => void;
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
                <ul className="flex flex-wrap gap-x-6 gap-y-2">
                    {ORDER.filter((name) => name in services).map((name) => {
                        const state = services[name];
                        // An engine that was never installed (PostgreSQL) reports inactive: show it quietly.
                        const label =
                            state === 'active'
                                ? 'Running'
                                : state === 'failed'
                                  ? 'Failed'
                                  : state === 'inactive'
                                    ? 'Stopped'
                                    : 'Unknown';

                        return (
                            <li
                                key={name}
                                className="flex items-center gap-2 text-sm"
                            >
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
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
