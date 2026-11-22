import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { DeploymentLog } from '@/components/upentra/deployment-log';
import type { DeploymentStageRow } from '@/types/apps';

const stages = (
    overrides: Partial<Record<string, Partial<DeploymentStageRow>>> = {},
): DeploymentStageRow[] =>
    ['cloning', 'installing', 'building', 'deploying', 'testing'].map(
        (stage) => ({
            stage: stage as DeploymentStageRow['stage'],
            status: 'pending',
            output: '',
            ...overrides[stage],
        }),
    );

describe('DeploymentLog', () => {
    it('shows the running stage by default', () => {
        render(
            <DeploymentLog
                stages={stages({
                    cloning: { status: 'done', output: 'Cloned.\n' },
                    installing: {
                        status: 'running',
                        output: 'Installing deps\n',
                    },
                })}
                live={{}}
            />,
        );

        expect(
            screen.getByRole('region', { name: 'Installing output' }),
        ).toHaveTextContent('Installing deps');
        expect(
            screen.getByRole('button', { name: /Installing/ }),
        ).toHaveAttribute('aria-pressed', 'true');
    });

    it('switches to the stage you pick', () => {
        render(
            <DeploymentLog
                stages={stages({
                    cloning: { status: 'done', output: 'Cloned.\n' },
                    installing: { status: 'running', output: 'npm ci\n' },
                })}
                live={{}}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /Cloning/ }));

        expect(
            screen.getByRole('region', { name: 'Cloning output' }),
        ).toHaveTextContent('Cloned.');
    });

    it('appends live output to its stage', () => {
        render(
            <DeploymentLog
                stages={stages({
                    building: { status: 'running', output: 'vite build\n' },
                })}
                live={{ building: 'dist/index.html 1.2 kB\n' }}
            />,
        );

        expect(
            screen.getByRole('region', { name: 'Building output' }),
        ).toHaveTextContent('vite build dist/index.html 1.2 kB');
    });

    it('opens on the stage that failed', () => {
        render(
            <DeploymentLog
                stages={stages({
                    cloning: { status: 'done' },
                    installing: {
                        status: 'failed',
                        output: 'Your lock file is out of date\n',
                    },
                })}
                live={{}}
            />,
        );

        expect(
            screen.getByRole('region', { name: 'Installing output' }),
        ).toHaveTextContent('Your lock file is out of date');
    });

    it('says when a stage was skipped', () => {
        render(
            <DeploymentLog
                stages={stages({
                    cloning: { status: 'done' },
                    installing: { status: 'skipped' },
                    building: { status: 'skipped' },
                    deploying: { status: 'running' },
                })}
                live={{}}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /Building/ }));

        expect(
            screen.getByRole('region', { name: 'Building output' }),
        ).toHaveTextContent(
            'Nothing to do for this app, so this step was skipped.',
        );
    });
});
