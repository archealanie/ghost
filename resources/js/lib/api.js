const token = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

export class ApiError extends Error {
    constructor(message, status, errors = {}) {
        super(message);
        this.status = status;
        this.errors = errors;
    }
}

async function request(method, url, body, raw = false) {
    const res = await fetch(`/api${url}`, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': token(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: body ? JSON.stringify(body) : undefined,
    });

    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
        const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
        throw new ApiError(first ?? data.message ?? `Request failed (${res.status})`, res.status, data.errors ?? {});
    }

    return raw ? data : (data.data ?? data);
}

export const api = {
    get: (url) => request('GET', url),
    raw: (url) => request('GET', url, undefined, true),
    put: (url, body) => request('PUT', url, body),
    patch: (url, body) => request('PATCH', url, body),
    delete: (url) => request('DELETE', url),
    post: (url, body) => request('POST', url, body),
};
