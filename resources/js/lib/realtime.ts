import { configureEcho, echo, useEcho } from '@laravel/echo-react';

/**
 * Live updates go through Reverb. The VITE_REVERB_* values are baked in when the assets are
 * built, so a production build made without them has no app key, and Pusher throws "You must
 * pass your app key" as soon as a page subscribes, which blanks the whole page.
 *
 * Without a key we skip live updates instead: pages fall back to their own polling
 * (servers/show and apps/show reload every few seconds while something is running).
 */
export const realtimeEnabled = Boolean(import.meta.env.VITE_REVERB_APP_KEY);

if (realtimeEnabled) {
    configureEcho({ broadcaster: 'reverb' });
} else if (import.meta.env.PROD) {
    console.warn(
        'Live updates are off: VITE_REVERB_APP_KEY was not set when the assets were built. ' +
            'Set the REVERB_* and VITE_REVERB_* values in .env and rebuild (npm run build).',
    );
}

const noop = () => undefined;

/**
 * useEcho when live updates are on, otherwise a no-op. `realtimeEnabled` never changes after
 * the bundle loads, so every render calls the same hooks.
 */
export const useLiveEcho: typeof useEcho = realtimeEnabled
    ? useEcho
    : ((() => ({
          leaveChannel: noop,
          leave: noop,
          stopListening: noop,
          listen: noop,
          channel: noop,
      })) as unknown as typeof useEcho);

/** The Echo instance, or null when live updates are off. */
export function liveEcho(): ReturnType<typeof echo> | null {
    return realtimeEnabled ? echo() : null;
}
