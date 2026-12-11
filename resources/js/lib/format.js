export const time = (iso) => (iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }) : '');

export const tokens = (n) => (n >= 1000 ? `${(n / 1000).toFixed(1)}k` : `${n ?? 0}`);

export const STEP_LABELS = {
    analyze: 'Planning the change',
    implement: 'Implementing',
    review: 'Reviewing the diff',
    test: 'Running tests',
};

export const ENGINE_LABELS = { claude: 'Claude', codex: 'Codex' };
