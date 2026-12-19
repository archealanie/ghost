// Review rounds: verdict labels, plus which rounds you cleared from the Organization card.
// Cleared rounds leave the card only; the Runs page "Review findings" tab keeps them all.

export const VERDICTS = {
    changes: { text: 'Sent back', color: 'var(--amber)' },
    pass: { text: 'Passed', color: 'var(--green)' },
    tests_fail: { text: 'Tests failed', color: 'var(--red)' },
    tests_pass: { text: 'Tests passed', color: 'var(--green)' },
    failed: { text: 'Failed', color: 'var(--red)' },
    stopped: { text: 'Stopped', color: 'var(--muted)' },
    running: { text: 'Checking…', color: 'var(--info)' },
    done: { text: 'Done', color: 'var(--muted)' },
};

export const SENT_BACK = ['changes', 'tests_fail', 'failed'];

// { [requestId]: highest run id cleared }. Rounds after that id show on the card again.
const CLEARED_KEY = 'ghost.reviewRounds.cleared';
const MAX_REQUESTS = 300;

export function loadCleared() {
    try {
        return JSON.parse(localStorage.getItem(CLEARED_KEY) ?? '{}') ?? {};
    } catch {
        return {};
    }
}

export function saveCleared(map) {
    const entries = Object.entries(map).sort((a, b) => a[1] - b[1]).slice(-MAX_REQUESTS);
    localStorage.setItem(CLEARED_KEY, JSON.stringify(Object.fromEntries(entries)));
}

export const isCleared = (map, round) => (map[round.work_request_id] ?? 0) >= round.id;

export const findingsLink = (projectId) => (projectId ? `/runs?tab=findings&project=${projectId}` : '/runs?tab=findings');
