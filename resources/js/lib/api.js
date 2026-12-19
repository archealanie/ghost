const token = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

export class ApiError extends Error {
    constructor(message, status, errors = {}, data = {}) {
        super(message);
        this.status = status;
        this.errors = errors;
        this.data = data; // e.g. { hint: 'stop' } when a stop-like message was sent while a run is active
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
        throw new ApiError(first ?? data.message ?? `Request failed (${res.status})`, res.status, data.errors ?? {}, data);
    }

    return raw ? data : (data.data ?? data);
}

export const api = {
    get: (url) => request('GET', url),
    raw: (url, body = undefined, method = 'GET') => request(method, url, body, true),
    put: (url, body) => request('PUT', url, body),
    patch: (url, body) => request('PATCH', url, body),
    delete: (url) => request('DELETE', url),
    post: (url, body) => request('POST', url, body),
    /** Multipart upload (e.g. an image): the browser sets the content type with its boundary. */
    upload: async (url, form) => {
        const res = await fetch(`/api${url}`, { method: 'POST', body: form, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token(), 'X-Requested-With': 'XMLHttpRequest' } });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
            const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
            throw new ApiError(first ?? data.message ?? `Upload failed (${res.status})`, res.status, data.errors ?? {}, data);
        }
        return data.data ?? data;
    },
};
