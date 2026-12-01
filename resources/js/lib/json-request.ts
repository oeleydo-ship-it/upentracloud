/**
 * JSON requests to the app with the XSRF cookie Laravel sets. Rejects with the server's
 * `error` (or validation) message so callers can show it as-is.
 */
export async function jsonRequest<T>(
    method: 'GET' | 'POST' | 'PUT' | 'DELETE',
    url: string,
    body?: unknown,
): Promise<T> {
    const xsrf = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];
    const isForm = body instanceof FormData;

    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            ...(body !== undefined && !isForm
                ? { 'Content-Type': 'application/json' }
                : {}),
            ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : {}),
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
