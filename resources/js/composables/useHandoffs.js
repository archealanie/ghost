import { computed } from 'vue';
import { ENGINE_LABELS, STEP_TASKS } from '../lib/agents';

/**
 * Turns the current request's runs and approvals into the handoff chain the Organization screen animates:
 * You → Ghost → agent → agent → You (gate) → agent … → Ghost → You (done).
 */
export function useHandoffs(store) {
    return computed(() => {
        const req = store.currentRequest;
        if (!req) return [];

        const runs = [...(req.runs ?? store.runs ?? [])].sort((a, b) => a.id - b.id);
        const approvals = [...(req.approvals ?? [])];

        const items = [{ from: 'you', to: 'ghost', text: `Request: ${req.title}`, kind: 'task', at: req.created_at, engine: '' }];
        const events = [
            ...runs.map((r) => ({ type: 'run', at: r.started_at ?? r.created_at, id: r.id, r })),
            ...approvals.map((a) => ({ type: 'gate', at: a.created_at, id: a.id, a })),
            ...approvals.filter((a) => a.decided_at).map((a) => ({ type: 'decision', at: a.decided_at, id: a.id, a })),
        ].sort((x, y) => (x.at ?? '').localeCompare(y.at ?? '') || x.id - y.id);

        let prev = 'ghost';
        for (const e of events) {
            if (e.type === 'run') {
                const r = e.r;
                const fix = r.step === 'implement' && runs.some((o) => o.step === 'implement' && o.id < r.id);
                items.push({
                    from: prev,
                    to: r.agent_key,
                    text: fix ? `Fix findings: ${STEP_TASKS[r.step]}` : STEP_TASKS[r.step] ?? r.step,
                    kind: fix ? 'issue' : 'task',
                    at: e.at,
                    engine: ENGINE_LABELS[r.engine] ?? r.engine,
                });
                prev = r.agent_key;
                if (r.status === 'failed') {
                    items.push({ from: r.agent_key, to: 'ghost', text: `Failed: ${(r.output ?? '').slice(0, 80)}`, kind: 'issue', at: r.finished_at, engine: '' });
                    prev = 'ghost';
                }
            } else if (e.type === 'gate') {
                items.push({ from: prev, to: 'you', text: e.a.title, kind: 'gate', at: e.at, engine: '' });
            } else {
                const ok = e.a.status === 'approved';
                items.push({
                    from: 'you',
                    to: 'ghost',
                    text: ok ? 'Approved' : `Changes requested${e.a.feedback ? `: ${e.a.feedback}` : ''}`,
                    kind: ok ? 'task' : 'issue',
                    at: e.at,
                    engine: '',
                });
                prev = 'ghost';
            }
        }

        if (req.status === 'completed') {
            // A question ends with its answer, a local setup with its report, shown in full in the feed.
            const answer = ['question', 'setup'].includes(req.type) && req.summary;
            items.push({ from: 'ghost', to: 'you', text: answer ? `Answered: ${req.title}` : `Done: ${req.title}`, detail: answer || null, kind: 'done', at: req.updated_at, engine: '' });
        }
        if (req.status === 'failed') items.push({ from: 'ghost', to: 'you', text: req.summary ?? 'Run failed', kind: 'issue', at: req.updated_at, engine: '' });

        return items;
    });
}
