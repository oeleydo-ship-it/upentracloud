<?php

declare(strict_types=1);

namespace App\Domains\Platform\Services;

use App\Domains\Platform\Enums\PlatformSettingKey;
use App\Models\User;

/**
 * The panel's brand colours: a sidebar colour and a primary (buttons, links, focus rings).
 *
 * A super admin picks the platform default (Admin > Settings > General); each user may
 * override it for themselves (Settings > Appearance). The user's choice wins, then the
 * platform's, then Teal. A theme is a preset name, or "custom" with two hex colours.
 *
 * Teal is the stylesheet's own default, so it needs no CSS. Every other theme is turned
 * into CSS variables here, printed in the page head for a flash-free first paint and sent
 * as a shared Inertia prop so a change applies without a reload. Readable foregrounds and
 * the dark-mode variants are derived; resources/js/lib/brand-theme.ts mirrors this for the
 * live preview, so keep the two in step.
 */
final class BrandTheme
{
    public const DEFAULT_PRESET = 'teal';

    public const CUSTOM = 'custom';

    /** @var array<string, array{label: string, sidebar: string, primary: string}> */
    public const PRESETS = [
        'teal' => ['label' => 'Teal', 'sidebar' => '#103532', 'primary' => '#056555'],
        'navy' => ['label' => 'Navy', 'sidebar' => '#081b4b', 'primary' => '#0069ff'],
        'graphite' => ['label' => 'Graphite', 'sidebar' => '#1c232b', 'primary' => '#2b59c3'],
        'plum' => ['label' => 'Plum', 'sidebar' => '#2b1739', 'primary' => '#7c3aed'],
        'rose' => ['label' => 'Rose', 'sidebar' => '#2a1420', 'primary' => '#be185d'],
    ];

    public const HEX_PATTERN = '/^#[0-9a-fA-F]{6}$/';

    private const WHITE = '#ffffff';

    private const INK = '#0a1414';

    /** The dark-mode page background, which the primary must stand out from. */
    private const DARK_SURFACE = '#18201f';

    public function __construct(private readonly PlatformSettings $settings) {}

    /** @return array<string, mixed> Validation rules for a theme in a request. */
    public static function rules(): array
    {
        return [
            'preset' => ['required', 'string', 'in:'.implode(',', [...array_keys(self::PRESETS), self::CUSTOM])],
            'sidebar' => ['required_if:preset,'.self::CUSTOM, 'nullable', 'string', 'regex:'.self::HEX_PATTERN],
            'primary' => ['required_if:preset,'.self::CUSTOM, 'nullable', 'string', 'regex:'.self::HEX_PATTERN],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'sidebar.regex' => 'Enter the sidebar colour as a hex code like #103532.',
            'primary.regex' => 'Enter the primary colour as a hex code like #056555.',
            'sidebar.required_if' => 'Pick a sidebar colour.',
            'primary.required_if' => 'Pick a primary colour.',
        ];
    }

    /**
     * A validated request's theme in its stored form: presets keep only their name.
     *
     * @param  array{preset: string, sidebar?: string|null, primary?: string|null}  $validated
     * @return array{preset: string, sidebar?: string, primary?: string}
     */
    public static function normalize(array $validated): array
    {
        if ($validated['preset'] !== self::CUSTOM) {
            return ['preset' => $validated['preset']];
        }

        return [
            'preset' => self::CUSTOM,
            'sidebar' => strtolower((string) $validated['sidebar']),
            'primary' => strtolower((string) $validated['primary']),
        ];
    }

    /**
     * A stored theme with its colours filled in, or null when it isn't a usable theme.
     *
     * @return array{preset: string, sidebar: string, primary: string}|null
     */
    public static function resolve(mixed $stored): ?array
    {
        if (! is_array($stored) || ! is_string($stored['preset'] ?? null)) {
            return null;
        }

        $preset = $stored['preset'];

        if (isset(self::PRESETS[$preset])) {
            return ['preset' => $preset, 'sidebar' => self::PRESETS[$preset]['sidebar'], 'primary' => self::PRESETS[$preset]['primary']];
        }

        $sidebar = $stored['sidebar'] ?? null;
        $primary = $stored['primary'] ?? null;

        if ($preset !== self::CUSTOM || ! is_string($sidebar) || ! is_string($primary)
            || ! preg_match(self::HEX_PATTERN, $sidebar) || ! preg_match(self::HEX_PATTERN, $primary)) {
            return null;
        }

        return ['preset' => self::CUSTOM, 'sidebar' => strtolower($sidebar), 'primary' => strtolower($primary)];
    }

    /** @return array{preset: string, sidebar: string, primary: string} */
    public static function teal(): array
    {
        return self::resolve(['preset' => self::DEFAULT_PRESET]) ?? throw new \LogicException('Teal preset missing.');
    }

    /** @return array{preset: string, sidebar: string, primary: string} The super admin's default, or Teal. */
    public function platform(): array
    {
        return self::resolve($this->settings->get(PlatformSettingKey::BrandTheme)) ?? self::teal();
    }

    /** @return array{preset: string, sidebar: string, primary: string}|null The user's own override. */
    public function forUser(?User $user): ?array
    {
        return $user === null ? null : self::resolve($user->brand_theme);
    }

    /** @return array{preset: string, sidebar: string, primary: string} What this user sees. */
    public function effective(?User $user): array
    {
        return $this->forUser($user) ?? $this->platform();
    }

    /**
     * The stylesheet for a theme, or '' for the built-in Teal look. The selectors outrank
     * app.css's `:root` and `.dark`, whichever order the two load in.
     *
     * @param  array{preset: string, sidebar: string, primary: string}  $theme
     */
    public static function css(array $theme): string
    {
        if ($theme['preset'] === self::DEFAULT_PRESET) {
            return '';
        }

        return 'html:root{'.self::declarations(self::lightVars($theme['sidebar'], $theme['primary'])).'}'
            .'html.dark{'.self::declarations(self::darkVars($theme['sidebar'], $theme['primary'])).'}';
    }

    /** @return array<string, string> */
    public static function lightVars(string $sidebar, string $primary): array
    {
        return [
            ...self::sidebarVars($sidebar, $primary),
            ...self::primaryVars($primary, self::mix($primary, self::WHITE, 0.92)),
        ];
    }

    /** @return array<string, string> */
    public static function darkVars(string $sidebar, string $primary): array
    {
        // Darken until it reads as a dark-mode sidebar, however pale the light one is.
        for ($step = 0; $step < 40 && self::luminance($sidebar) > 0.015; $step++) {
            $sidebar = self::mix($sidebar, '#000000', 0.1);
        }
        $primary = self::ensureContrast($primary, self::DARK_SURFACE, 4.5);

        return [
            ...self::sidebarVars($sidebar, $primary),
            ...self::primaryVars($primary, self::mix($primary, self::DARK_SURFACE, 0.84)),
        ];
    }

    /** @return array<string, string> */
    private static function sidebarVars(string $sidebar, string $primary): array
    {
        $ink = self::readableOn($sidebar);
        $soft = self::mix($ink, $sidebar, 0.16);

        return [
            '--sidebar' => $sidebar,
            '--sidebar-foreground' => self::contrast($soft, $sidebar) >= 4.5 ? $soft : $ink,
            '--sidebar-accent' => self::mix($sidebar, $ink, 0.13),
            '--sidebar-accent-foreground' => $ink,
            '--sidebar-border' => self::mix($sidebar, $ink, 0.1),
            '--sidebar-primary' => $primary,
            '--sidebar-primary-foreground' => self::readableOn($primary),
            '--sidebar-ring' => self::ensureContrast($primary, $sidebar, 3),
        ];
    }

    /** @return array<string, string> */
    private static function primaryVars(string $primary, string $accent): array
    {
        return [
            '--primary' => $primary,
            '--primary-foreground' => self::readableOn($primary),
            '--ring' => $primary,
            '--signal' => $primary,
            '--chart-1' => $primary,
            '--accent' => $accent,
        ];
    }

    /** White or near-black, whichever reads better on the colour. */
    public static function readableOn(string $background): string
    {
        return self::contrast(self::WHITE, $background) >= self::contrast(self::INK, $background) ? self::WHITE : self::INK;
    }

    /** WCAG contrast ratio between two hex colours (1 to 21). */
    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** The colour, moved toward white or black in steps until it reaches the ratio against the background. */
    public static function ensureContrast(string $color, string $against, float $ratio): string
    {
        $toward = self::luminance($against) < 0.5 ? self::WHITE : '#000000';

        for ($step = 0; $step <= 10 && self::contrast($color, $against) < $ratio; $step++) {
            $color = self::mix($color, $toward, 0.1);
        }

        return $color;
    }

    /** Relative luminance (WCAG 2). */
    public static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(function (int $channel): float {
            $c = $channel / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** `$a` moved toward `$b` by `$amount` (0 to 1). */
    public static function mix(string $a, string $b, float $amount): string
    {
        $from = self::rgb($a);
        $to = self::rgb($b);

        return '#'.implode('', array_map(
            fn (int $i): string => str_pad(dechex((int) round($from[$i] + ($to[$i] - $from[$i]) * $amount)), 2, '0', STR_PAD_LEFT),
            [0, 1, 2],
        ));
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }

    /** @param  array<string, string>  $vars */
    private static function declarations(array $vars): string
    {
        return implode('', array_map(fn (string $name, string $value): string => "{$name}:{$value};", array_keys($vars), $vars));
    }

    /**
     * The props the appearance pickers need.
     *
     * @return list<array{value: string, label: string, sidebar: string, primary: string}>
     */
    public static function presetOptions(): array
    {
        return array_map(
            fn (string $key, array $preset): array => ['value' => $key, 'label' => $preset['label'], 'sidebar' => $preset['sidebar'], 'primary' => $preset['primary']],
            array_keys(self::PRESETS),
            self::PRESETS,
        );
    }
}
