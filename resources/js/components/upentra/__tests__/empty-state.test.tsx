import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { EmptyState } from '@/components/upentra/empty-state';

describe('EmptyState', () => {
    it('renders the title as a heading, the description and the action', () => {
        render(
            <EmptyState
                title="Connect your first server"
                description="You'll deploy apps to it next."
                action={<button type="button">Add server</button>}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'Connect your first server' }),
        ).toBeInTheDocument();
        expect(
            screen.getByText("You'll deploy apps to it next."),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Add server' }),
        ).toBeInTheDocument();
    });
});
