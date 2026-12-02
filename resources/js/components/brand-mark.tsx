import { usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { cn } from '@/lib/utils';

/** The logo uploaded in Admin > Settings > General, or null for the Upentra mark. */
export function useLogoUrl(): string | null {
    const { logoUrl } = usePage().props as { logoUrl?: string | null };

    return typeof logoUrl === 'string' && logoUrl !== '' ? logoUrl : null;
}

/** The app name from Admin > Settings > General (falls back to "Upentra"). */
export function useAppName(): string {
    const { name } = usePage().props as { name?: unknown };

    return typeof name === 'string' && name !== '' ? name : 'Upentra';
}

/**
 * The platform's logo: the uploaded image when there is one, otherwise the Upentra mark
 * on a dark tile. `className` sizes the box; the image keeps its aspect ratio inside it.
 */
export default function BrandMark({ className }: { className?: string }) {
    const logoUrl = useLogoUrl();
    const appName = useAppName();

    if (logoUrl) {
        return (
            <span
                className={cn(
                    'flex shrink-0 items-center justify-center overflow-hidden rounded-md',
                    className,
                )}
            >
                <img
                    src={logoUrl}
                    alt={`${appName} logo`}
                    className="size-full object-contain"
                />
            </span>
        );
    }

    return (
        <span
            className={cn(
                'flex shrink-0 items-center justify-center rounded-md bg-sidebar text-white',
                className,
            )}
        >
            <AppLogoIcon className="size-[78%]" />
        </span>
    );
}
