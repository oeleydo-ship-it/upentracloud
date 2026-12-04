import { confirmIdentity, needsStepUp } from '@/lib/step-up';

/** The XSRF header Laravel expects, from the cookie it sets. */
export function xsrfHeader(): Record<string, string> {
    const xsrf = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];

    return xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {};
}

/**
 * POST JSON and hand back the status and body without throwing on an error status, for
 * callers that show the server's error themselves. Asks the user to confirm it's them, then
 * retries once, when the server requires it.
 */
export async function postJson<T>(
    url: string,
    body: unknown,
): Promise<{ ok: boolean; data: T }> {
    const send = () =>
        fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...xsrfHeader(),
            },
            body: JSON.stringify(body),
        });

    let response = await send();
    let data = (await response.json().catch(() => ({}))) as T;

    if (needsStepUp(response.status, data) && (await confirmIdentity())) {
        response = await send();
        data = (await response.json().catch(() => ({}))) as T;
    }

    return { ok: response.ok, data };
}

/**
 * JSON requests to the app with the XSRF cookie Laravel sets. Rejects with the server's
 * `error` (or validation) message so callers can show it as-is. When the server asks the
 * user to confirm it's them first, the confirm dialog opens and the request is sent once
 * more after it succeeds.
 */
export async function jsonRequest<T>(
    method: 'GET' | 'POST' | 'PUT' | 'DELETE',
    url: string,
    body?: unknown,
    retried = false,
    extraHeaders: Record<string, string> = {},
): Promise<T> {
    const isForm = body instanceof FormData;

    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            ...extraHeaders,
            ...(body !== undefined && !isForm
                ? { 'Content-Type': 'application/json' }
                : {}),
            ...xsrfHeader(),
        },
        ...(body === undefined
            ? {}
            : { body: isForm ? body : JSON.stringify(body) }),
    });

    const data = (await response.json().catch(() => ({}))) as {
        error?: string;
        message?: string;
        errors?: Record<string, string[]>;
    };

    if (!retried && needsStepUp(response.status, data)) {
        if (await confirmIdentity()) {
            return jsonRequest<T>(method, url, body, true, extraHeaders);
        }

        throw new Error('Cancelled. Confirm it’s you to continue.');
    }

    if (!response.ok) {
        const firstError = data.errors
            ? Object.values(data.errors)[0]?.[0]
            : undefined;
        throw new Error(
            data.error ??
                firstError ??
                data.message ??
                `Request failed (HTTP ${response.status}).`,
        );
    }

    return data as T;
}

/**
 * Marks a request the page sends on its own (polling), so it doesn't count as the user
 * being active for the super admin idle timeout.
 */
export const BACKGROUND_HEADERS = { 'X-Upentra-Background': '1' };

/** GET JSON in the background: see BACKGROUND_HEADERS. */
export function pollJson<T>(url: string): Promise<T> {
    return jsonRequest<T>('GET', url, undefined, false, BACKGROUND_HEADERS);
}
