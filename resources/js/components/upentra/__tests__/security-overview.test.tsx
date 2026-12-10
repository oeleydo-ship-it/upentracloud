import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { SecurityOverview } from '@/components/upentra/wordpress-security/security-overview';
import type { Overview } from '@/components/upentra/wordpress-security/types';

function overview(overrides: Partial<Overview['score']> = {}): Overview {
    return {
        readiness: { state: 'ready', message: '' },
        canManage: true,
        score: {
            value: null,
            rating: null,
            basedOn: 0,
            of: 0,
            checks: [],
            scannedAt: null,
            ...overrides,
        },
        cards: {
            activeThreats: 0,
            malwareScanned: false,
            vulnerabilities: { open: 0, bySeverity: {} },
            plugins: { installed: 0, active: 0, of: 6 },
            lastScan: null,
            firewall: { active: false, plugin: null },
            ssl: { status: 'missing', expiresAt: null },
            core: { version: null, update: null, checked: true },
        },
        inventoryAt: null,
        runningScan: null,
        runningAction: null,
    };
}

describe('SecurityOverview', () => {
    it('says Not Scanned instead of inventing a score', () => {
        render(<SecurityOverview overview={overview()} />);

        expect(
            screen.getByText('Run a scan to get a score.'),
        ).toBeInTheDocument();
        expect(screen.queryByText('/100')).not.toBeInTheDocument();
        expect(screen.getAllByText('Not Scanned').length).toBeGreaterThan(1);
    });

    it('shows the score, its rating and which checks it is based on', () => {
        render(
            <SecurityOverview
                overview={overview({
                    value: 81,
                    rating: 'Good',
                    basedOn: 1,
                    of: 2,
                    checks: [
                        {
                            key: 'vulnerabilities',
                            label: 'Known vulnerabilities',
                            ran: true,
                            deduction: 19,
                            detail: '',
                        },
                        {
                            key: 'malware',
                            label: 'Malware scan',
                            ran: false,
                            deduction: 0,
                            detail: '',
                        },
                    ],
                })}
            />,
        );

        expect(screen.getByText('Good')).toBeInTheDocument();
        expect(screen.getByText('Based on 1 of 2 checks')).toBeInTheDocument();
        expect(screen.getByText('−19')).toBeInTheDocument();
        expect(screen.getByText('Not checked')).toBeInTheDocument();
    });
});
