import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { DeploymentTrack } from '@/components/upentra/deployment-track';

describe('DeploymentTrack', () => {
    it('marks the running stage as the current step', () => {
        render(
            <DeploymentTrack
                stages={[
                    { key: 'queued', label: 'Queued', status: 'done' },
                    { key: 'cloning', label: 'Cloning', status: 'running' },
                    {
                        key: 'installing',
                        label: 'Installing',
                        status: 'pending',
                    },
                ]}
            />,
        );

        const current = screen.getByRole('listitem', { current: 'step' });
        expect(current).toHaveTextContent('Cloning');
        expect(current).toHaveAttribute('data-status', 'running');
    });

    it('stops the line at a failed stage and has no current step', () => {
        render(
            <DeploymentTrack
                stages={[
                    { key: 'queued', label: 'Queued', status: 'done' },
                    { key: 'cloning', label: 'Cloning', status: 'failed' },
                    {
                        key: 'installing',
                        label: 'Installing',
                        status: 'pending',
                    },
                ]}
            />,
        );

        expect(
            screen.getByText('Cloning').closest('[data-status]'),
        ).toHaveAttribute('data-status', 'failed');
        expect(screen.queryByRole('listitem', { current: 'step' })).toBeNull();
        expect(
            screen.getByText('Installing').closest('[data-status]'),
        ).toHaveAttribute('data-line', 'stopped');
    });

    it('describes each stage status for screen readers', () => {
        render(
            <DeploymentTrack
                stages={[
                    { key: 'queued', label: 'Queued', status: 'done' },
                    { key: 'building', label: 'Building', status: 'failed' },
                ]}
            />,
        );

        expect(
            screen.getByRole('list', { name: 'Deployment progress' }),
        ).toBeInTheDocument();
        expect(screen.getByText('Queued: done')).toBeInTheDocument();
        expect(screen.getByText('Building: failed')).toBeInTheDocument();
    });

    it('keeps the line lit through a skipped stage', () => {
        render(
            <DeploymentTrack
                stages={[
                    { key: 'cloning', label: 'Cloning', status: 'done' },
                    { key: 'building', label: 'Building', status: 'skipped' },
                    { key: 'deploying', label: 'Deploying', status: 'running' },
                ]}
            />,
        );

        const skipped = screen.getByText('Building').closest('[data-status]');
        expect(skipped).toHaveAttribute('data-status', 'skipped');
        expect(skipped).toHaveTextContent('Building: skipped');
        expect(
            screen.getByText('Deploying').closest('[data-status]'),
        ).toHaveAttribute('data-line', 'lit');
    });
});
