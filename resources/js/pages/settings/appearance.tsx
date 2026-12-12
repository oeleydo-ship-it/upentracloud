import { Head } from '@inertiajs/react';
import AppearanceTabs from '@/components/appearance-tabs';
import Heading from '@/components/heading';
import { BrandThemePicker } from '@/components/upentra/brand-theme-picker';
import type { BrandPreset, BrandTheme } from '@/lib/brand-theme';
import { edit as editAppearance } from '@/routes/appearance';

export default function Appearance({
    theme,
    platformTheme,
    presets,
}: {
    theme: BrandTheme | null;
    platformTheme: BrandTheme;
    presets: BrandPreset[];
}) {
    return (
        <>
            <Head title="Appearance settings" />

            <h1 className="sr-only">Appearance settings</h1>

            <div className="space-y-10">
                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title="Mode"
                        description="Light, dark, or follow your system. Saved on this device."
                    />
                    <AppearanceTabs />
                </div>

                <div className="space-y-6">
                    <Heading
                        variant="small"
                        title="Colours"
                        description="The sidebar and primary colours of the panel. Saved to your account, so they follow you to every device."
                    />
                    <BrandThemePicker
                        presets={presets}
                        value={theme}
                        fallback={platformTheme}
                        fallbackLabel="the platform default"
                        action="/settings/appearance/theme"
                        livePreview
                    />
                </div>
            </div>
        </>
    );
}

Appearance.layout = {
    breadcrumbs: [
        {
            title: 'Appearance settings',
            href: editAppearance(),
        },
    ],
};
