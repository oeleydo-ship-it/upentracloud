import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach } from 'vite-plus/test';

// jsdom has no ResizeObserver; Radix components (checkbox, tooltip) measure themselves with it.
globalThis.ResizeObserver ??= class {
    observe(): void {}
    unobserve(): void {}
    disconnect(): void {}
};

afterEach(() => {
    cleanup();
});
