import { Link } from '@inertiajs/react';
import { TemplateIcon } from '@/components/upentra/template-icon';
import type { TemplateSummary } from '@/types/marketplace';

export function memoryLabel(megabytes: number): string {
    return megabytes >= 1024
        ? `${Math.round((megabytes / 1024) * 10) / 10} GB`
        : `${megabytes} MB`;
}

/** Category first, then a case-insensitive search over names and descriptions. */
export function filterTemplates(
    templates: TemplateSummary[],
    category: string | null,
    query: string,
): TemplateSummary[] {
    const needle = query.trim().toLowerCase();

    return templates.filter(
        (t) =>
            (category === null || t.category === category) &&
            (needle === '' ||
                t.name.toLowerCase().includes(needle) ||
                t.description.toLowerCase().includes(needle)),
    );
}

/** Marketplace templates are the one place the dashboard uses cards (spec §17). */
export function TemplateCard({ template }: { template: TemplateSummary }) {
    return (
        <Link
            href={`/marketplace/${template.slug}`}
            className="group flex h-full flex-col gap-3 rounded-[10px] border bg-card p-4 transition-colors hover:border-foreground/30 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        >
            <div className="flex items-center gap-3">
                <span className="flex size-10 shrink-0 items-center justify-center rounded-md bg-mist text-foreground dark:bg-accent">
                    <TemplateIcon
                        icon={template.icon}
                        slug={template.slug}
                        className="size-8"
                    />
                </span>
                <div className="min-w-0">
                    <p className="truncate font-medium group-hover:underline">
                        {template.name}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {template.categoryLabel}
                    </p>
                </div>
            </div>
            <p className="line-clamp-2 flex-1 text-sm text-muted-foreground">
                {template.description}
            </p>
            <p className="text-xs text-muted-foreground">
                Needs {memoryLabel(template.minRamMb)} memory
            </p>
        </Link>
    );
}
