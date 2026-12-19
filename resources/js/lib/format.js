// Every time shown in Ghost uses this zone (config ghost.timezone, default Asia/Manila).
export const TZ = (typeof document !== 'undefined' && document.querySelector('meta[name="ghost-timezone"]')?.content) || 'Asia/Manila';

export const time = (iso) =>
    iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false, timeZone: TZ }) : '';

export const tokens = (n) => `${((n ?? 0) / 1000).toFixed(1)}k`;

export const ago = (iso) => {
    if (!iso) return '—';
    const s = (Date.now() - new Date(iso).getTime()) / 1000;
    if (s < 60) return 'now';
    if (s < 3600) return `${Math.round(s / 60)}m ago`;
    if (s < 86400) return `${Math.round(s / 3600)}h ago`;
    return `${Math.round(s / 86400)}d ago`;
};

export const duration = (from, to = null) => {
    if (!from) return '';
    const s = Math.max(0, Math.round(((to ? new Date(to) : new Date()) - new Date(from)) / 1000));
    return `${Math.floor(s / 60)}m ${String(s % 60).padStart(2, '0')}s`;
};

export const clock = (from, to = null) => {
    if (!from) return '00:00';
    const s = Math.max(0, Math.round(((to ? new Date(to) : new Date()) - new Date(from)) / 1000));
    const h = Math.floor(s / 3600);
    const mm = String(Math.floor((s % 3600) / 60)).padStart(2, '0');
    const ss = String(s % 60).padStart(2, '0');
    return h ? `${h}:${mm}:${ss}` : `${mm}:${ss}`;
};

// Shared elapsed times so every page shows the same numbers.
export const FINISHED = ['completed', 'failed', 'stopped', 'rejected'];

// Whole request: from creation until it finished (or now while it is still going).
export const requestElapsed = (req, now = Date.now()) =>
    req?.created_at ? clock(req.created_at, FINISHED.includes(req.status) ? req.updated_at : new Date(now)) : '';

// The step that is running right now: its latest running run, from its start until now.
export const currentRun = (req) => [...(req?.runs ?? [])].reverse().find((r) => r.status === 'running') ?? null;
export const stepElapsed = (run, now = Date.now()) =>
    run?.started_at ? clock(run.started_at, run.finished_at ?? new Date(now)) : '';
