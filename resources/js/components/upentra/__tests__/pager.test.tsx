import { render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vite-plus/test';
import { Pager } from '@/components/upentra/pager';

describe('Pager', () => {
    afterEach(() => window.history.replaceState(null, '', '/'));

    it('shows where you are and keeps the filters in its links', () => {
        window.history.replaceState(null, '', '/admin/users?q=a&page=2');

        render(<Pager meta={{ page: 2, lastPage: 3, total: 120 }} />);

        expect(screen.getByText('Page 2 of 3')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Previous' }).getAttribute('href'),
        ).toBe('/admin/users?q=a&page=1');
        expect(
            screen.getByRole('link', { name: 'Next' }).getAttribute('href'),
        ).toBe('/admin/users?q=a&page=3');
    });

    it('hides Previous on the first page', () => {
        render(<Pager meta={{ page: 1, lastPage: 2, total: 60 }} />);

        expect(screen.queryByRole('link', { name: 'Previous' })).toBeNull();
    });

    it('renders nothing for a single page', () => {
        const { container } = render(
            <Pager meta={{ page: 1, lastPage: 1, total: 3 }} />,
        );

        expect(container).toBeEmptyDOMElement();
    });
});
