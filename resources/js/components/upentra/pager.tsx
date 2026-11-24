import { Link } from '@inertiajs/react';

export type PageMeta = { page: number; lastPage: number; total: number };

export type Paged<T> = { data: T[]; meta: PageMeta };

/** The current URL's query string with only `page` changed. */
function pageHref(page: number): string {
    const params = new URLSearchParams(window.location.search);
    params.set('page', String(page));

    return `${window.location.pathname}?${params.toString()}`;
}

/** Previous / next links for an admin list. Renders nothing on a single page. */
export function Pager({ meta }: { meta: PageMeta }) {
    if (meta.lastPage <= 1) {
        return null;
    }

    const linkClass =
        'rounded-md border px-3 py-1.5 font-medium hover:bg-accent';

    return (
        <nav
            aria-label="Pages"
            className="flex flex-wrap items-center gap-3 text-sm"
        >
            {meta.page > 1 ? (
                <Link href={pageHref(meta.page - 1)} className={linkClass}>
                    Previous
                </Link>
            ) : null}
            <span className="text-muted-foreground">
                Page {meta.page} of {meta.lastPage}
            </span>
            {meta.page < meta.lastPage ? (
                <Link href={pageHref(meta.page + 1)} className={linkClass}>
                    Next
                </Link>
            ) : null}
        </nav>
    );
}
