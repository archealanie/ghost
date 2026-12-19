import { computed } from 'vue';
import { DEFAULT_AGENTS, STEP_AGENTS } from '../lib/agents';

/** Derived view state shared by Organization, Workflow and Agents screens. */
export function useOrgState(store) {
    const names = computed(() => Object.fromEntries((store.agents.length ? store.agents : DEFAULT_AGENTS).map((a) => [a.key, a.name])));

    const runs = computed(() => [...(store.currentRequest?.runs ?? [])].sort((a, b) => a.id - b.id));
    const pendingGate = computed(() => store.approvals.find((a) => a.work_request_id === store.currentRequest?.id) ?? null);

    const status = computed(() => {
        const s = {};
        for (const r of runs.value) {
            if (!r.agent_key) continue;
            s[r.agent_key] = r.status === 'running' ? 'working' : r.status === 'failed' ? 'failed' : 'done';
        }
        if (pendingGate.value) {
            const run = runs.value.find((r) => r.id === pendingGate.value.agent_run_id) ?? runs.value.at(-1);
            if (run?.agent_key) s[run.agent_key] = 'waiting on you';
        }
        const active = ['queued', 'running', 'needs_approval', 'paused'].includes(store.currentRequest?.status);
        if (!active) for (const k of Object.keys(s)) if (s[k] !== 'failed') s[k] = 'idle';
        // Agents whose phases you left out of this request: dimmed, they will not run.
        const phases = store.currentRequest?.phases;
        if (active && phases) {
            const picked = new Set(phases.flatMap((p) => STEP_AGENTS[p] ?? []));
            for (const keys of Object.values(STEP_AGENTS)) for (const k of keys) if (!picked.has(k) && !s[k]) s[k] = 'skipped';
        }
        return s;
    });

    const lastRun = (step) => [...runs.value].reverse().find((r) => r.step === step);
    const stepState = (...steps) => {
        const r = steps.map(lastRun).find(Boolean);
        if (!r) return 'Pending';
        return { running: 'In progress', succeeded: 'Ready', failed: 'Failed' }[r.status] ?? 'Pending';
    };

    const outputs = computed(() => {
        const req = store.currentRequest;
        const resultGate = (req?.approvals ?? []).find((a) => ['final', 'handoff'].includes(a.kind));
        return {
            pr: req?.status === 'completed' ? 'Ready' : resultGate?.status === 'pending' ? 'In progress' : req?.status === 'failed' ? 'Failed' : 'Pending',
            adr: stepState('architecture', 'spec', 'brief', 'plan', 'index'),
            test: stepState('test', 'verify', 'reproduce'),
            secr: stepState('security'),
            docs: stepState('docs'),
        };
    });

    // Ghost never opens a pull request. With git suggestions on, the run ends with PR text to copy;
    // with them off it just ends with changes for you to check.
    const git = computed(() => {
        const r = store.currentRequest;
        if (r && typeof r.suggest_git === 'boolean') return r.suggest_git;
        return store.project?.suggest_git !== false;
    });

    const working = computed(() => Object.values(status.value).filter((s) => s === 'working').length);

    const hubStatus = computed(() => {
        const r = store.currentRequest;
        if (!r) return 'ready';
        return { queued: 'planning', running: 'coordinating', needs_approval: 'waiting on you', paused: 'paused', completed: 'done', failed: 'stopped', rejected: 'stopped', stopped: 'stopped' }[r.status] ?? 'ready';
    });

    const headline = computed(() => (working.value === 0 ? 'Agents are idle' : working.value === 1 ? '1 agent at work' : `${working.value} agents at work`));

    return { names, runs, status, outputs, git, working, hubStatus, headline, pendingGate };
}
