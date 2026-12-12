import { router, usePage } from '@inertiajs/react';
import { Check, RotateCcw } from 'lucide-react';
import { type FormEvent, useEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    applyBrandThemeCss,
    type BrandPreset,
    type BrandTheme,
    brandThemeCss,
    contrast,
    CUSTOM,
    HEX_PATTERN,
    type SharedBrandTheme,
} from '@/lib/brand-theme';
import { cn } from '@/lib/utils';

type Props = {
    presets: BrandPreset[];
    /** The saved choice, or null when following `fallback`. */
    value: BrandTheme | null;
    /** What applies with no choice saved: the platform default, or Teal for the platform itself. */
    fallback: BrandTheme;
    fallbackLabel: string;
    /** PUT saves, DELETE resets. */
    action: string;
    /** Preview on the whole panel while editing (only when the colours are the viewer's own). */
    livePreview?: boolean;
};

const presetName = (presets: BrandPreset[], theme: BrandTheme): string =>
    theme.preset === CUSTOM
        ? 'Custom'
        : (presets.find((p) => p.value === theme.preset)?.label ??
          theme.preset);

/** Sidebar + primary colour presets, custom pickers, save and reset. */
export function BrandThemePicker({
    presets,
    value,
    fallback,
    fallbackLabel,
    action,
    livePreview = false,
}: Props) {
    const start = value ?? fallback;
    const [preset, setPreset] = useState(start.preset);
    const [sidebar, setSidebar] = useState(start.sidebar);
    const [primary, setPrimary] = useState(start.primary);
    const [processing, setProcessing] = useState(false);
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const shared = usePage().props.brandTheme as SharedBrandTheme | undefined;

    // A save or reset comes back with new props: start over from them.
    useEffect(() => {
        const next = value ?? fallback;
        setPreset(next.preset);
        setSidebar(next.sidebar);
        setPrimary(next.primary);
    }, [value, fallback]);

    const draft: BrandTheme = useMemo(
        () => ({ preset, sidebar, primary }),
        [preset, sidebar, primary],
    );
    const valid = HEX_PATTERN.test(sidebar) && HEX_PATTERN.test(primary);

    // Show the draft on the whole panel; put the saved colours back when leaving.
    useEffect(() => {
        if (!livePreview || !valid) return;
        applyBrandThemeCss(brandThemeCss(draft));
    }, [livePreview, valid, draft]);
    const savedCss = useRef(shared?.css ?? '');
    useEffect(() => {
        savedCss.current = shared?.css ?? '';
    }, [shared?.css]);
    useEffect(() => {
        if (!livePreview) return;
        return () => applyBrandThemeCss(savedCss.current);
    }, [livePreview]);

    const choosePreset = (p: BrandPreset) => {
        setPreset(p.value);
        setSidebar(p.sidebar);
        setPrimary(p.primary);
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        router.put(
            action,
            preset === CUSTOM ? { preset, sidebar, primary } : { preset },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const reset = () => {
        router.delete(action, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
        });
    };

    const saved = value ?? fallback;
    const dirty =
        preset !== saved.preset ||
        sidebar.toLowerCase() !== saved.sidebar ||
        primary.toLowerCase() !== saved.primary;
    const lightPrimary =
        HEX_PATTERN.test(primary) && contrast(primary, '#ffffff') < 3;

    return (
        <form onSubmit={save} className="flex flex-col gap-5">
            <fieldset>
                <legend className="text-sm font-medium">Colour theme</legend>
                <p className="mt-1 text-sm text-muted-foreground">
                    {value
                        ? `Your own colours: ${presetName(presets, value)}.`
                        : `Using ${fallbackLabel}: ${presetName(presets, fallback)}.`}
                </p>
                <div
                    role="radiogroup"
                    aria-label="Colour theme"
                    className="mt-3 grid grid-cols-2 gap-2.5 sm:grid-cols-3"
                >
                    {[
                        ...presets,
                        {
                            value: CUSTOM,
                            label: 'Custom',
                            sidebar,
                            primary,
                            preset: CUSTOM,
                        } as BrandPreset,
                    ].map((p) => {
                        const selected = preset === p.value;
                        return (
                            <button
                                key={p.value}
                                type="button"
                                role="radio"
                                aria-checked={selected}
                                onClick={() =>
                                    p.value === CUSTOM
                                        ? setPreset(CUSTOM)
                                        : choosePreset(p)
                                }
                                className={cn(
                                    'flex items-center gap-3 rounded-lg border bg-card p-2.5 text-left text-sm transition-colors hover:bg-accent',
                                    selected &&
                                        'border-primary ring-1 ring-primary',
                                )}
                            >
                                <span
                                    aria-hidden
                                    className="flex h-9 w-12 shrink-0 items-end justify-end overflow-hidden rounded-md p-1.5"
                                    style={{
                                        backgroundColor: HEX_PATTERN.test(
                                            p.sidebar,
                                        )
                                            ? p.sidebar
                                            : undefined,
                                    }}
                                >
                                    <span
                                        className="size-3.5 rounded-full ring-2 ring-white/70"
                                        style={{
                                            backgroundColor: HEX_PATTERN.test(
                                                p.primary,
                                            )
                                                ? p.primary
                                                : undefined,
                                        }}
                                    />
                                </span>
                                <span className="flex-1 font-medium">
                                    {p.label}
                                </span>
                                {selected ? (
                                    <Check className="size-4 text-primary" />
                                ) : null}
                            </button>
                        );
                    })}
                </div>
            </fieldset>

            {preset === CUSTOM ? (
                <div className="grid gap-4 sm:grid-cols-2">
                    <ColorField
                        id="theme-sidebar"
                        label="Sidebar"
                        hint="The navigation bar's background."
                        value={sidebar}
                        onChange={setSidebar}
                        error={errors.sidebar}
                    />
                    <ColorField
                        id="theme-primary"
                        label="Primary"
                        hint="Buttons, links, focus rings and active tabs."
                        value={primary}
                        onChange={setPrimary}
                        error={errors.primary}
                    />
                </div>
            ) : null}

            {lightPrimary ? (
                <p className="text-sm text-caution">
                    This primary colour is light: button text turns dark to
                    stay readable, but links on white may be hard to read.
                </p>
            ) : null}
            {errors.preset ? (
                <p className="text-sm text-destructive">{errors.preset}</p>
            ) : null}

            <p className="text-sm text-muted-foreground">
                Text on the sidebar and on buttons switches between light and
                dark automatically, and dark mode gets a matching darker
                variant.
            </p>

            <div className="flex flex-wrap gap-2">
                <Button type="submit" disabled={processing || !valid || !dirty}>
                    Save colours
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    disabled={processing || value === null}
                    onClick={reset}
                >
                    <RotateCcw className="size-4" />
                    Reset to {fallbackLabel}
                </Button>
            </div>
        </form>
    );
}

function ColorField({
    id,
    label,
    hint,
    value,
    onChange,
    error,
}: {
    id: string;
    label: string;
    hint: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
}) {
    const invalid = !HEX_PATTERN.test(value);

    return (
        <div className="flex flex-col gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            <div className="flex items-center gap-2">
                <input
                    type="color"
                    aria-label={`${label} colour picker`}
                    value={invalid ? '#000000' : value.toLowerCase()}
                    onChange={(e) => onChange(e.target.value)}
                    className="h-9 w-11 shrink-0 cursor-pointer rounded-md border bg-card p-1"
                />
                <Input
                    id={id}
                    value={value}
                    maxLength={7}
                    spellCheck={false}
                    aria-invalid={invalid || !!error}
                    onChange={(e) => {
                        const next = e.target.value.trim();
                        onChange(next.startsWith('#') ? next : `#${next}`);
                    }}
                    className="font-mono"
                />
            </div>
            <p className="text-xs text-muted-foreground">{hint}</p>
            {invalid ? (
                <p className="text-xs text-destructive">
                    Use a hex code like #103532.
                </p>
            ) : error ? (
                <p className="text-xs text-destructive">{error}</p>
            ) : null}
        </div>
    );
}
