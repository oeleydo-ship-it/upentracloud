import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';
import { ProvisioningSteps } from '@/components/upentra/provisioning-steps';

const steps = [
    { key: 'wait-for-ssh', label: 'Connect over SSH', state: 'done' as const },
    {
        key: 'run-provisioning-script',
        label: 'Install the stack',
        state: 'failed' as const,
    },
    {
        key: 'install-agent',
        label: 'Install the metrics agent',
        state: 'pending' as const,
    },
];

describe('ProvisioningSteps', () => {
    it('marks each step state for sighted and screen reader users', () => {
        render(
            <ProvisioningSteps
                steps={steps}
                canRetry={false}
                onRetry={() => {}}
            />,
        );

        expect(
            screen.getByText('Install the stack').closest('[data-state]'),
        ).toHaveAttribute('data-state', 'failed');
        expect(screen.getByText('Connect over SSH: done')).toBeInTheDocument();
        expect(
            screen.getByText('Install the stack: failed'),
        ).toBeInTheDocument();
    });

    it('offers a retry on the failed step only when allowed', () => {
        const onRetry = vi.fn();
        const { rerender } = render(
            <ProvisioningSteps
                steps={steps}
                canRetry={false}
                onRetry={onRetry}
            />,
        );
        expect(
            screen.queryByRole('button', { name: 'Retry from this step' }),
        ).toBeNull();

        rerender(
            <ProvisioningSteps steps={steps} canRetry onRetry={onRetry} />,
        );
        screen.getByRole('button', { name: 'Retry from this step' }).click();
        expect(onRetry).toHaveBeenCalledOnce();
    });

    it('marks the running step as current', () => {
        render(
            <ProvisioningSteps
                steps={[
                    {
                        key: 'wait-for-ssh',
                        label: 'Connect over SSH',
                        state: 'running',
                    },
                ]}
                canRetry={false}
                onRetry={() => {}}
            />,
        );

        expect(
            screen.getByRole('listitem', { current: 'step' }),
        ).toHaveTextContent('Connect over SSH');
    });
});
