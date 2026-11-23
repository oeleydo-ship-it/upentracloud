import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { CronPanel } from '@/components/upentra/cron-panel';
import { DatabasesPanel } from '@/components/upentra/databases-panel';
import { formatRate, MetricChart } from '@/components/upentra/metric-chart';
import { WorkersPanel } from '@/components/upentra/workers-panel';
import { describeCron } from '@/lib/cron';
import type { DatabaseRow, DatabaseUserRow } from '@/types/operate';

const visit = vi.hoisted(() => ({
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
}));

vi.mock('@inertiajs/react', async (original) => ({
    ...(await original<typeof import('@inertiajs/react')>()),
    router: { ...visit, reload: vi.fn() },
    usePage: () => ({ props: { errors: {} }, flash: {} }),
}));

describe('describeCron', () => {
    it('reads common schedules in plain words', () => {
        expect(describeCron('* * * * *')).toBe('Every minute');
        expect(describeCron('*/5 * * * *')).toBe('Every 5 minutes');
        expect(describeCron('0 * * * *')).toBe('Every hour');
        expect(describeCron('15 * * * *')).toBe('Every hour at :15');
        expect(describeCron('0 0 * * *')).toBe('Every day at 00:00');
        expect(describeCron('30 3 * * *')).toBe('Every day at 03:30');
        expect(describeCron('0 0 * * 0')).toBe('Every Sunday at 00:00');
        expect(describeCron('0 0 1 * *')).toBe(
            'On day 1 of every month at 00:00',
        );
        expect(describeCron('0 3 * * 1-5')).toBe('Custom schedule');
        expect(describeCron('* * *')).toBeNull();
        expect(describeCron('@daily')).toBeNull();
    });
});

describe('MetricChart', () => {
    it('invites waiting when there is no data yet', () => {
        render(
            <MetricChart
                title="CPU"
                unit="percent"
                points={[]}
                series={[{ key: 'cpu', label: 'CPU' }]}
            />,
        );

        expect(
            screen.getByText('No data for this range yet.'),
        ).toBeInTheDocument();
    });

    it('shows the latest value with its unit', () => {
        render(
            <MetricChart
                title="Network"
                unit="rate"
                points={[
                    {
                        t: 1,
                        cpu: 1,
                        cpuMax: 1,
                        memoryPercent: 1,
                        diskPercent: 1,
                        rxBps: 2048,
                        txBps: 512,
                    },
                ]}
                series={[
                    { key: 'rxBps', label: 'In' },
                    { key: 'txBps', label: 'Out' },
                ]}
            />,
        );

        expect(screen.getByText('In 2.0 KB/s')).toBeInTheDocument();
        expect(screen.getByText('Out 512 B/s')).toBeInTheDocument();
    });

    it('formats rates', () => {
        expect(formatRate(0)).toBe('0 B/s');
        expect(formatRate(1536)).toBe('1.5 KB/s');
        expect(formatRate(5 * 1024 * 1024)).toBe('5.0 MB/s');
    });
});

const db: DatabaseRow = {
    ulid: 'd1',
    name: 'shop',
    engine: 'mysql',
    engineLabel: 'MySQL',
    host: '127.0.0.1',
    port: 3306,
    users: ['shop_app'],
};
const user: DatabaseUserRow = {
    ulid: 'u1',
    username: 'shop_app',
    engine: 'mysql',
    databases: ['d1'],
};

describe('DatabasesPanel', () => {
    it('shows connection details and a one-time password with a warning', () => {
        render(
            <DatabasesPanel
                serverUlid="s1"
                databases={[db]}
                users={[user]}
                postgresInstalled={false}
                canManage
                password={{ username: 'shop_app', password: 'Secret123' }}
            />,
        );

        expect(screen.getByText('127.0.0.1:3306')).toBeInTheDocument();
        expect(screen.getByText('Secret123')).toBeInTheDocument();
        expect(screen.getByText(/You won't see it again/)).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Install PostgreSQL' }),
        ).toBeInTheDocument();
    });

    it('deletes a database only after its name is typed', () => {
        const prompt = vi
            .spyOn(window, 'prompt')
            .mockReturnValueOnce('nope')
            .mockReturnValueOnce('shop');
        render(
            <DatabasesPanel
                serverUlid="s1"
                databases={[db]}
                users={[]}
                postgresInstalled
                canManage
                password={null}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Delete shop' }));
        fireEvent.click(screen.getByRole('button', { name: 'Delete shop' }));

        expect(prompt).toHaveBeenCalledTimes(2);
        expect(visit.delete).toHaveBeenCalledTimes(1);
        expect(visit.delete).toHaveBeenCalledWith(
            '/servers/s1/databases/d1',
            expect.objectContaining({ data: { confirm: 'shop' } }),
        );
    });

    it('hides every change from viewers', () => {
        render(
            <DatabasesPanel
                serverUlid="s1"
                databases={[db]}
                users={[user]}
                postgresInstalled
                canManage={false}
                password={null}
            />,
        );

        expect(
            screen.queryByRole('button', { name: /Delete|Create|Rotate/ }),
        ).toBeNull();
        expect(screen.getAllByText('shop').length).toBeGreaterThan(0);
        expect(screen.getByRole('checkbox')).toBeDisabled();
    });
});

describe('CronPanel', () => {
    it('previews a custom expression and offers a retry when out of sync', () => {
        render(
            <CronPanel
                serverUlid="s1"
                jobs={[]}
                presets={{
                    every_minute: '* * * * *',
                    hourly: '0 * * * *',
                    daily: '0 0 * * *',
                    weekly: '0 0 * * 0',
                    monthly: '0 0 1 * *',
                }}
                laravelApps={[{ ulid: 'a1', name: 'Shop' }]}
                outOfSync
                canManage
            />,
        );

        fireEvent.change(screen.getByLabelText('Schedule'), {
            target: { value: '*/10 * * * *' },
        });
        expect(screen.getByText('Every 10 minutes')).toBeInTheDocument();
        expect(
            screen.getByRole('button', {
                name: 'Add Laravel scheduler for Shop',
            }),
        ).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
        expect(visit.post).toHaveBeenCalledWith(
            '/servers/s1/cron-jobs/sync',
            {},
            expect.anything(),
        );
    });
});

describe('WorkersPanel', () => {
    it('shows each worker state from the status poll', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: true,
                json: async () => ({ w1: 'running' }),
            })),
        );
        render(
            <WorkersPanel
                serverUlid="s1"
                workers={[
                    {
                        ulid: 'w1',
                        command: 'php artisan queue:work',
                        directory: '/home/upentra',
                        processes: 2,
                        appName: null,
                        applicationUlid: null,
                    },
                ]}
                laravelApps={[]}
                outOfSync={false}
                canManage
            />,
        );

        expect(await screen.findByText('Running')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Restart' }));
        expect(visit.post).toHaveBeenCalledWith(
            '/servers/s1/workers/w1/restart',
            {},
            expect.anything(),
        );
        vi.unstubAllGlobals();
    });
});
