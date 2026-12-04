import { Cloud } from 'lucide-react';
import { cn } from '@/lib/utils';

/** Plain lettered tiles in each provider's colour: no copied logo artwork. */
const MARKS: Record<string, { letters: string; className: string }> = {
    digitalocean: { letters: 'DO', className: 'bg-[#0069ff] text-white' },
    hetzner: { letters: 'H', className: 'bg-[#d50c2d] text-white' },
    contabo: { letters: 'C', className: 'bg-[#1d4e89] text-white' },
    vultr: { letters: 'V', className: 'bg-[#007bfc] text-white' },
    linode: { letters: 'L', className: 'bg-[#00a95c] text-white' },
    aws: { letters: 'AWS', className: 'bg-[#232f3e] text-[#ff9900]' },
    gcp: { letters: 'GC', className: 'bg-[#4285f4] text-white' },
    hostinger: { letters: 'H', className: 'bg-[#673de6] text-white' },
};

export function ProviderMark({
    provider,
    size = 'md',
}: {
    provider: string;
    size?: 'md' | 'lg';
}) {
    const mark = MARKS[provider];
    const box = size === 'lg' ? 'size-14 text-base' : 'size-11 text-xs';

    if (mark === undefined) {
        return (
            <span
                aria-hidden="true"
                className={cn(
                    'flex shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary',
                    box,
                )}
            >
                <Cloud className="size-5" />
            </span>
        );
    }

    return (
        <span
            aria-hidden="true"
            className={cn(
                'flex shrink-0 items-center justify-center rounded-xl font-bold tracking-tight',
                box,
                mark.className,
            )}
        >
            {mark.letters}
        </span>
    );
}
