import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { DestroyServerDialog } from '@/components/upentra/destroy-server-dialog';

const { del, cancelAll } = vi.hoisted(() => ({ del: vi.fn(), cancelAll: vi.fn() }));

vi.mock('@inertiajs/react', async (original) => ({
    ...(await original<typeof import('@inertiajs/react')>()),
    router: { delete: del, cancelAll },
}));

const server = {
    ulid: '01SERVER',
    name: 'web-1',
    mode: 'managed',
    provider: 'DigitalOcean',
    region: 'ams3',
    ipv4: '203.0.113.5',
    appsCount: 0,
    databasesCount: 1,
};

describe('DestroyServerDialog', () => {
    beforeEach(() => {
        del.mockReset();
    });

    it('enables destroy only once the exact name is typed', () => {
        render(<DestroyServerDialog server={server} onClose={() => {}} />);

        const button = screen.getByRole('button', { name: 'Destroy Server' });
        const input = screen.getByLabelText(/to confirm/);
        expect(button).toBeDisabled();

        fireEvent.change(input, { target: { value: 'WEB-1' } });
        expect(button).toBeDisabled();

        fireEvent.change(input, { target: { value: 'web-1' } });
        expect(button).toBeEnabled();

        fireEvent.click(button);
        expect(del).toHaveBeenCalledWith(
            '/servers/01SERVER',
            expect.objectContaining({ data: { confirm_name: 'web-1' } }),
        );
    });

    it('blocks deletion and lists the apps when the server still has some', () => {
        render(
            <DestroyServerDialog
                server={{ ...server, appsCount: 2 }}
                apps={[
                    { ulid: 'A1', name: 'shop' },
                    { ulid: 'A2', name: 'blog' },
                ]}
                onClose={() => {}}
            />,
        );

        expect(screen.getByText('This server still has 2 apps installed')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'shop' })).toHaveAttribute('href', '/apps/A1?tab=settings');
        expect(screen.queryByLabelText(/to confirm/)).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Destroy Server' })).not.toBeInTheDocument();
    });

    it('uses the apps count when the page has no app list', () => {
        render(<DestroyServerDialog server={{ ...server, appsCount: 1 }} onClose={() => {}} />);

        expect(screen.getByText('This server still has 1 app installed')).toBeInTheDocument();
    });

    it('says disconnect for a BYO server', () => {
        render(<DestroyServerDialog server={{ ...server, mode: 'byo' }} onClose={() => {}} />);

        expect(screen.getByRole('button', { name: 'Disconnect Server' })).toBeDisabled();
    });
});
