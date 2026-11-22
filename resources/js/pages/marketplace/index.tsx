import { Head } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Input } from '@/components/ui/input';
import {
    TemplateCard,
    filterTemplates,
} from '@/components/upentra/template-card';
import { cn } from '@/lib/utils';
import type { TemplateSummary } from '@/types/marketplace';

export default function Marketplace({
    templates,
}: {
    templates: TemplateSummary[];
    can: { install: boolean };
}) {
    const [category, setCategory] = useState<string | null>(null);
    const [query, setQuery] = useState('');
    const categories = useMemo(
        () =>
            [
                ...new Map(
                    templates.map((t) => [t.category, t.categoryLabel]),
                ).entries(),
            ].sort((a, b) => a[1].localeCompare(b[1])),
        [templates],
    );
    const shown = filterTemplates(templates, category, query);

    return (
        <>
            <Head title="Marketplace" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Marketplace
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Ready-made apps you can run on your server in one click,
                        each with its own address and HTTPS.
                    </p>
                </div>

                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div
                        role="group"
                        aria-label="Category"
                        className="flex flex-wrap gap-1"
                    >
                        {[
                            [null, 'All'] as [string | null, string],
                            ...categories,
                        ].map(([value, label]) => (
                            <button
                                key={value ?? 'all'}
                                type="button"
                                aria-pressed={category === value}
                                onClick={() => setCategory(value)}
                                className={cn(
                                    'rounded-md px-2.5 py-1 text-[13px] transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                    category === value
                                        ? 'bg-foreground text-background'
                                        : 'text-muted-foreground hover:bg-accent hover:text-foreground',
                                )}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                    <div className="relative sm:w-64">
                        <Search
                            aria-hidden
                            className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            type="search"
                            aria-label="Search apps"
                            placeholder="Search apps"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            className="pl-8"
                        />
                    </div>
                </div>

                {shown.length === 0 ? (
                    <p className="text-muted-foreground">
                        No apps match. Try another category or search.
                    </p>
                ) : (
                    <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                        {shown.map((t) => (
                            <li key={t.slug}>
                                <TemplateCard template={t} />
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

Marketplace.layout = {
    breadcrumbs: [{ title: 'Marketplace', href: '/marketplace' }],
};
