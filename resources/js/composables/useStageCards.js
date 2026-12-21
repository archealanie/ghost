import { computed } from 'vue';
import { AGENT_NAMES, ENGINE_LABELS, STEP_LABELS } from '../lib/agents';
import { stageList } from '../lib/stages';

const GATE_NAMES = { plan: 'Plan approved', architecture: 'Architecture approved', design: 'UI design chosen', environment: 'Environment ready', review: 'Review findings', handoff: 'Ready for you', memory: 'Memory checked' };
const WRITES = { adr: '.aiw/adr/NNN-*.md', architecture: '.aiw/architecture.md', onboarding: '.aiw/*.md' };

const TONES = {
    done: ['Done', '--green'],
    approved: ['Approved', '--green'],
    completed: ['Complete', '--green'],
    running: ['Running', '--info'],
    queued: ['Queued', '--muted'],
    waiting: ['Needs you', '--amber'],
    paused: ['Paused', '--amber'],
    sent_back: ['Sent back', '--amber'],
    failed: ['Failed', '--red'],
    stopped: ['Stopped', '--red'],
    rejected: ['Rejected', '--red'],
};
export const tone = (s) => {
    const [sLabel, color] = TONES[s] ?? TONES.queued;
    return { sLabel, sColor: `var(${color})`, sBg: `color-mix(in srgb, var(${color}) 15%, transparent)` };
};

/** The request's stages as pipeline cards, which run belongs to which card, and the files handed over. */
export function useStageCards(req, def) {
    const stories = computed(() => req.value?.stories ?? []);

    function gateCard(st) {
        const title = GATE_NAMES[st.gate] ?? (st.final ? 'Final approval' : st.gate);
        const handoff = st.final && title === 'Ready for you';
        return {
            key: st.key, kind: 'gate', title, status: st.status, approval: st.approval,
            agent: handoff ? 'You' : 'Approval gate',
            engine: 'You',
            artifact: handoff ? (req.value?.suggest_git === false ? 'changes to check' : 'branch, commit and PR suggestions') : st.approval?.title ?? title.toLowerCase(),
            showBar: false, pct: 0, attempts: 0,
        };
    }

    function stepCard(st) {
        const { step, last } = st;
        const agent = step.agent === 'developer' ? (last?.agent_name ?? AGENT_NAMES[req.value?.overrides?.developers?.[0]] ?? 'Backend / Frontend Dev') : AGENT_NAMES[step.agent] ?? step.agent;
        const perStory = step.per_story && stories.value.length > 1;
        const doneStories = new Set(st.runs.filter((r) => r.status === 'succeeded').map((r) => r.story)).size;
        const mode = req.value?.overrides?.engine ? 'switched' : req.value?.engine_mode === 'auto' ? 'auto' : 'manual';
        return {
            key: step.id, kind: 'step', step, last, status: st.status, attempts: st.runs.length,
            agent: `${agent}${perStory ? ` × ${stories.value.length} stories` : ''}`,
            title: STEP_LABELS[step.id] ?? step.id,
            engine: last ? `${ENGINE_LABELS[last.engine] ?? last.engine} · ${last.model ?? last.tier ?? ''} (${mode})` : step.when ? 'runs only if security-sensitive' : 'router decides',
            artifact: last?.artifact ?? (step.writes ? WRITES[step.writes] ?? step.writes : 'code (working tree)'),
            pct: perStory ? Math.round((doneStories / stories.value.length) * 100) : st.status === 'running' ? 50 : 100,
            showBar: st.status === 'running' || (perStory && doneStories > 0 && doneStories < stories.value.length),
            inputs: (step.reads ?? []).join('\n'),
        };
    }

    const cards = computed(() => stageList(def.value, req.value).map((st) => ({ ...(st.kind === 'gate' ? gateCard(st) : stepCard(st)), ...tone(st.status) })));

    // run id -> card key. Helper runs outside the workflow (diagnose, git suggestions) sit with the step before them.
    const stageOfRun = computed(() => {
        const keys = cards.value.filter((c) => c.kind === 'step').map((c) => c.key);
        const map = {};
        let at = keys[0] ?? null;
        for (const r of req.value?.runs ?? []) {
            if (keys.includes(r.step)) at = r.step;
            map[r.id] = at;
        }
        return map;
    });

    // Every file a step produced, who wrote it and which of this request's steps read it.
    const handoffs = computed(() => {
        const steps = cards.value.filter((c) => c.kind === 'step');
        return steps.map((c) => {
            const readers = steps.map((x) => x.step).filter((s) => s.id !== c.key && (s.reads ?? []).some((r) => r === c.step.writes || (r === 'diff' && !c.step.writes) || (r === 'story' && c.step.split_stories) || (r === 'adr' && c.step.writes === 'adr')));
            return {
                file: c.last?.artifact ?? (c.step.writes ? c.artifact : `working-tree diff (${c.title.toLowerCase()})`),
                from: c.agent,
                to: readers.length ? [...new Set(readers.map((s) => (s.agent === 'developer' ? 'Devs' : AGENT_NAMES[s.agent])))].join(', ') : 'You',
                status: { done: 'Delivered', running: 'Writing…', failed: 'Failed', stopped: 'Stopped', sent_back: 'Delivered' }[c.status] ?? 'Pending',
                color: c.sColor,
            };
        });
    });

    return { stories, cards, stageOfRun, handoffs };
}
