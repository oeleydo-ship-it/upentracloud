import { router } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

/** A dense, borderless-sided table for admin lists (spec §17: tables, no radius). */
export function AdminTable({
    columns,
    children,
    minWidth = 720,
}: {
    columns: string[];
    children: ReactNode;
    minWidth?: number;
}) {
    return (
        <div className="overflow-x-auto">
            <table
                className="w-full border-y bg-card text-left text-sm"
                style={{ minWidth }}
            >
                <thead className="text-muted-foreground">
                    <tr className="border-b">
                        {columns.map((column) => (
                            <th key={column} className="px-3 py-2 font-medium">
                                {column}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>{children}</tbody>
            </table>
        </div>
    );
}

export function Row({ children }: { children: ReactNode }) {
    return (
        <tr className="border-b align-top last:border-0 hover:bg-accent/50">
            {children}
        </tr>
    );
}

export function Cell({
    children,
    className,
}: {
    children: ReactNode;
    className?: string;
}) {
    return <td className={cn('px-3 py-2.5', className)}>{children}</td>;
}

/** The row shown in place of data when a filtered list is empty. */
export function EmptyRow({
    columns,
    children,
}: {
    columns: number;
    children: ReactNode;
}) {
    return (
        <tr>
            <td
                colSpan={columns}
                className="px-3 py-8 text-center text-muted-foreground"
            >
                {children}
            </td>
        </tr>
    );
}

/**
 * Search plus any filters, sent as a GET so the URL can be shared. `filters`
 * are the current values; changing one starts again at page 1.
 */
export function AdminFilters({
    filters,
    placeholder,
    children,
}: {
    filters: Record<string, string | null>;
    placeholder: string;
    children?: (set: (key: string, value: string) => void) => ReactNode;
}) {
    const visit = (next: Record<string, string | null>) => {
        const query = Object.fromEntries(
            Object.entries(next).filter(
                (entry): entry is [string, string] =>
                    entry[1] !== null && entry[1] !== '',
            ),
        );
        router.get(window.location.pathname, query, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const submit = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        const q = new FormData(e.currentTarget).get('q');
        visit({ ...filters, q: typeof q === 'string' ? q : null });
    };

    return (
        <form
            role="search"
            onSubmit={submit}
            className="flex flex-wrap items-center gap-2"
        >
            <Input
                name="q"
                type="search"
                defaultValue={filters.q ?? ''}
                placeholder={placeholder}
                aria-label="Search"
                maxLength={100}
                className="w-72"
            />
            {children?.((key, value) => visit({ ...filters, [key]: value }))}
            <Button type="submit" variant="outline">
                Search
            </Button>
        </form>
    );
}

export function formatDate(iso: string | null): string {
    if (iso === null) {
        return '—';
    }

    return new Date(iso).toLocaleDateString(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
}

export function formatDateTime(iso: string | null): string {
    if (iso === null) {
        return '—';
    }

    return new Date(iso).toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

/** A native select for one list filter; the empty option clears it. */
export function FilterSelect({
    label,
    value,
    options,
    allLabel,
    onChange,
}: {
    label: string;
    value: string | null;
    options: { value: string; label: string }[];
    allLabel: string;
    onChange: (value: string) => void;
}) {
    return (
        <select
            aria-label={label}
            value={value ?? ''}
            onChange={(e) => onChange(e.target.value)}
            className="h-9 rounded-md border bg-transparent px-2 text-sm shadow-xs focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
        >
            <option value="">{allLabel}</option>
            {options.map((option) => (
                <option key={option.value} value={option.value}>
                    {option.label}
                </option>
            ))}
        </select>
    );
}
