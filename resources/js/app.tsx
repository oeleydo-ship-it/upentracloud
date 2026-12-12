import { createInertiaApp, router } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AppLayout from '@/layouts/app-layout';
import AdminLayout from '@/layouts/admin-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { syncBrandTheme } from '@/lib/brand-theme';
// Configures Echo for live updates, or turns them off when no Reverb key was built in.
import '@/lib/realtime';

// Set by the setup wizard / admin settings; rendered into app.blade.php.
const appName =
    document
        .querySelector('meta[name="application-name"]')
        ?.getAttribute('content') ||
    import.meta.env.VITE_APP_NAME ||
    'Upentra Cloud';

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name.startsWith('auth/') || name.startsWith('install/'):
                return AuthLayout;
            case name.startsWith('admin/'):
                return AdminLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                {app}
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        // Follows the brand colours (teal by default, or the admin's / user's pick).
        color: 'var(--primary)',
    },
});

// This will set light / dark mode on load...
initializeTheme();

// Brand colours changed (saved in Settings > Appearance or by a super admin): restyle
// without a reload. The first paint already has them from app.blade.php.
router.on('navigate', (event) => syncBrandTheme(event.detail.page.props));
