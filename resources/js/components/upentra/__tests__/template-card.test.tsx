import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import {
    TemplateCard,
    filterTemplates,
} from '@/components/upentra/template-card';
import type { TemplateSummary } from '@/types/marketplace';

const make = (overrides: Partial<TemplateSummary>): TemplateSummary => ({
    slug: 'wordpress',
    name: 'WordPress',
    icon: 'newspaper',
    category: 'cms',
    categoryLabel: 'CMS',
    description: 'Websites and blogs.',
    version: '6.7.1',
    minRamMb: 512,
    ...overrides,
});

describe('TemplateCard', () => {
    it('shows the name, category and memory it needs, linking to the install page', () => {
        render(<TemplateCard template={make({ minRamMb: 2048 })} />);

        const link = screen.getByRole('link', { name: /WordPress/ });
        expect(link).toHaveAttribute('href', '/marketplace/wordpress');
        expect(link).toHaveTextContent('CMS');
        expect(link).toHaveTextContent('Needs 2 GB memory');
        expect(link).toHaveTextContent('Websites and blogs.');
    });

    it('shows sub-gigabyte memory in megabytes', () => {
        render(<TemplateCard template={make({ minRamMb: 256 })} />);

        expect(screen.getByRole('link')).toHaveTextContent(
            'Needs 256 MB memory',
        );
    });
});

describe('filterTemplates', () => {
    const all = [
        make({}),
        make({
            slug: 'n8n',
            name: 'n8n',
            category: 'automation',
            description: 'Workflow automation.',
        }),
        make({ slug: 'ghost', name: 'Ghost', description: 'Newsletters.' }),
    ];

    it('filters by category', () => {
        expect(filterTemplates(all, 'cms', '').map((t) => t.slug)).toEqual([
            'wordpress',
            'ghost',
        ]);
    });

    it('searches names and descriptions, ignoring case', () => {
        expect(
            filterTemplates(all, null, 'WORKFLOW').map((t) => t.slug),
        ).toEqual(['n8n']);
        expect(filterTemplates(all, null, 'gho').map((t) => t.slug)).toEqual([
            'ghost',
        ]);
        expect(filterTemplates(all, 'automation', 'ghost')).toEqual([]);
    });
});
