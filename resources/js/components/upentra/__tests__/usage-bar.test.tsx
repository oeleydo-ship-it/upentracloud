import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { UsageBar } from '@/components/upentra/usage-bar';

describe('UsageBar', () => {
    it('shows used of limit with an accessible meter', () => {
        render(<UsageBar label="Servers" used={2} limit={3} />);

        expect(screen.getByText('2 of 3')).toBeInTheDocument();
        const meter = screen.getByRole('meter', { name: 'Servers' });
        expect(meter).toHaveAttribute('aria-valuenow', '2');
        expect(meter).toHaveAttribute('aria-valuemax', '3');
    });

    it('says unlimited and draws no meter when there is no limit', () => {
        render(<UsageBar label="Apps" used={40} limit={null} />);

        expect(screen.getByText('40 · unlimited')).toBeInTheDocument();
        expect(screen.queryByRole('meter')).toBeNull();
    });

    it('marks the limit as reached', () => {
        render(<UsageBar label="Members" used={1} limit={1} />);

        expect(screen.getByText('Limit reached')).toBeInTheDocument();
    });
});
