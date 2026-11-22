import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { StatusDot } from '@/components/upentra/status-dot';

describe('StatusDot', () => {
    it('always renders a text label for the status', () => {
        render(<StatusDot status="offline" />);

        expect(screen.getByText('Offline')).toBeInTheDocument();
    });

    it('uses a custom label when given', () => {
        render(<StatusDot status="ready" label="Deployed" />);

        expect(screen.getByText('Deployed')).toBeInTheDocument();
    });

    it.each([
        ['ready', 'live'],
        ['running', 'caution'],
        ['pending', 'caution'],
        ['failed', 'halt'],
        ['offline', 'halt'],
    ] as const)('maps %s to the %s tone', (status, tone) => {
        const { container } = render(<StatusDot status={status} />);

        expect(container.firstElementChild).toHaveAttribute('data-tone', tone);
    });
});
