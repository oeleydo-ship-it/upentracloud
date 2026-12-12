/**
 * Brand colours on the client. The server prints the stylesheet in the page head for the
 * first paint (app/Domains/Platform/Services/BrandTheme.php) and sends it again as the
 * `brandTheme` shared prop; `syncBrandTheme` keeps the head's <style> in step after each
 * visit. `brandThemeCss` mirrors the PHP derivation for the live preview on the settings
 * pages, so keep the two in step.
 */

export type BrandTheme = {
    preset: string;
    sidebar: string;
    primary: string;
};

export type SharedBrandTheme = BrandTheme & { css: string };

export type BrandPreset = BrandTheme & { value: string; label: string };

export const DEFAULT_PRESET = 'teal';
export const CUSTOM = 'custom';
export const HEX_PATTERN = /^#[0-9a-fA-F]{6}$/;

const WHITE = '#ffffff';
const INK = '#0a1414';
const DARK_SURFACE = '#18201f';
const STYLE_ID = 'brand-theme';

const rgb = (hex: string): [number, number, number] => {
    const h = hex.replace('#', '');

    return [
        parseInt(h.slice(0, 2), 16),
        parseInt(h.slice(2, 4), 16),
        parseInt(h.slice(4, 6), 16),
    ];
};

export function luminance(hex: string): number {
    const [r, g, b] = rgb(hex).map((channel) => {
        const c = channel / 255;

        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function contrast(a: string, b: string): number {
    const la = luminance(a);
    const lb = luminance(b);

    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

export function mix(a: string, b: string, amount: number): string {
    const from = rgb(a);
    const to = rgb(b);

    return (
        '#' +
        [0, 1, 2]
            .map((i) =>
                Math.round(from[i] + (to[i] - from[i]) * amount)
                    .toString(16)
                    .padStart(2, '0'),
            )
            .join('')
    );
}

export function readableOn(background: string): string {
    return contrast(WHITE, background) >= contrast(INK, background)
        ? WHITE
        : INK;
}

function ensureContrast(color: string, against: string, ratio: number): string {
    const toward = luminance(against) < 0.5 ? WHITE : '#000000';
    let result = color;

    for (let step = 0; step <= 10 && contrast(result, against) < ratio; step++) {
        result = mix(result, toward, 0.1);
    }

    return result;
}

function sidebarVars(sidebar: string, primary: string): Record<string, string> {
    const ink = readableOn(sidebar);
    const soft = mix(ink, sidebar, 0.16);

    return {
        '--sidebar': sidebar,
        '--sidebar-foreground': contrast(soft, sidebar) >= 4.5 ? soft : ink,
        '--sidebar-accent': mix(sidebar, ink, 0.13),
        '--sidebar-accent-foreground': ink,
        '--sidebar-border': mix(sidebar, ink, 0.1),
        '--sidebar-primary': primary,
        '--sidebar-primary-foreground': readableOn(primary),
        '--sidebar-ring': ensureContrast(primary, sidebar, 3),
    };
}

function primaryVars(primary: string, accent: string): Record<string, string> {
    return {
        '--primary': primary,
        '--primary-foreground': readableOn(primary),
        '--ring': primary,
        '--signal': primary,
        '--chart-1': primary,
        '--accent': accent,
    };
}

const declarations = (vars: Record<string, string>): string =>
    Object.entries(vars)
        .map(([name, value]) => `${name}:${value};`)
        .join('');

/** The stylesheet for a theme; '' for the built-in Teal look. */
export function brandThemeCss(theme: BrandTheme): string {
    if (theme.preset === DEFAULT_PRESET) {
        return '';
    }

    const sidebar = theme.sidebar.toLowerCase();
    const primary = theme.primary.toLowerCase();

    if (!HEX_PATTERN.test(sidebar) || !HEX_PATTERN.test(primary)) {
        return '';
    }

    // Darken until it reads as a dark-mode sidebar, however pale the light one is.
    let darkSidebar = sidebar;
    for (let step = 0; step < 40 && luminance(darkSidebar) > 0.015; step++) {
        darkSidebar = mix(darkSidebar, '#000000', 0.1);
    }
    const darkPrimary = ensureContrast(primary, DARK_SURFACE, 4.5);

    return (
        'html:root{' +
        declarations({
            ...sidebarVars(sidebar, primary),
            ...primaryVars(primary, mix(primary, WHITE, 0.92)),
        }) +
        '}html.dark{' +
        declarations({
            ...sidebarVars(darkSidebar, darkPrimary),
            ...primaryVars(darkPrimary, mix(darkPrimary, DARK_SURFACE, 0.84)),
        }) +
        '}'
    );
}

/** Puts a stylesheet in the head's brand <style>, creating it if the page has none. */
export function applyBrandThemeCss(css: string): void {
    if (typeof document === 'undefined') {
        return;
    }

    let style = document.getElementById(STYLE_ID) as HTMLStyleElement | null;

    if (!style) {
        style = document.createElement('style');
        style.id = STYLE_ID;
        document.head.appendChild(style);
    }

    if (style.textContent !== css) {
        style.textContent = css;
    }
}

/** Applies the shared prop's stylesheet, if the page sent one. */
export function syncBrandTheme(props: Record<string, unknown>): void {
    const theme = props.brandTheme as SharedBrandTheme | undefined;

    if (theme && typeof theme.css === 'string') {
        applyBrandThemeCss(theme.css);
    }
}
