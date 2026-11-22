import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { TaskLog } from '@/components/upentra/task-log';

describe('TaskLog', () => {
    it('renders the output as preformatted text in a labelled region', () => {
        render(
            <TaskLog
                title="Provision server"
                output={'::step:: system\nReading package lists...\n'}
                live={false}
            />,
        );

        const region = screen.getByRole('region', {
            name: 'Provision server output',
        });
        expect(region).toHaveTextContent('Reading package lists...');
        expect(region.querySelector('pre')).not.toBeNull();
    });

    it('shows step markers as readable headings', () => {
        render(
            <TaskLog
                title="Provision server"
                output={'::step:: docker\ninstalling\n'}
                live={false}
            />,
        );

        expect(screen.getByText('docker')).toHaveAttribute('data-step-marker');
    });

    it('says when there is no output yet', () => {
        render(<TaskLog title="Provision server" output="" live />);

        expect(screen.getByText('Waiting for output…')).toBeInTheDocument();
    });
});
