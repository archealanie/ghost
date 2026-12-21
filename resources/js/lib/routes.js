// Where work goes when an agent fails: a check that finds problems sends it back to the step that fixes
// them (the workflow's verdict.retry, `loop` in /api/workflows); an error is retried, then pauses the run.
// Mirrors WorkflowRunner: checkVerdict, climb, afterDiagnosis and recover.
import { ENGINE_LABELS, STEP_LABELS } from './agents';

export const sentBack = (run) => run.status === 'succeeded' && ['changes', 'tests_fail'].includes(run.verdict);

const label = (step) => STEP_LABELS[step] ?? step;
const engine = (run) => ENGINE_LABELS[run.engine] ?? run.engine;
const picked = (req, step) => !req.phases || req.phases.includes(step);

/** run id -> "Story 5 · try 2", counted per step and story. */
export function runNames(runs) {
    const seen = {};
    const names = {};
    for (const r of runs) {
        const key = `${r.step}|${r.story ?? ''}`;
        seen[key] = (seen[key] ?? 0) + 1;
        names[r.id] = [r.story && `Story ${r.story}`, seen[key] > 1 && `try ${seen[key]}`].filter(Boolean).join(' · ');
    }
    return names;
}

/** The check that sent this run its work, looking past the diagnosis and retries in between. */
function sender(runs, i) {
    for (let k = i - 1; k >= 0; k--) {
        const r = runs[k];
        if (r.story !== runs[i].story) return null;
        if (sentBack(r)) return r;
        if (r.status !== 'failed' && !['diagnose', 'refine'].includes(r.step)) return null;
    }
    return null;
}

/**
 * What happened after one agent run: { out, back }, each { text, why, to } or null.
 * out: where it went when it failed. back: who sent this work here.
 */
export function routeOf(req, def, runId) {
    const runs = req?.runs ?? [];
    const i = runs.findIndex((r) => r.id === runId);
    if (i < 0) return { out: null, back: null };
    const run = runs[i];
    const next = runs[i + 1] ?? null;
    const names = runNames(runs);
    const name = (r) => [label(r.step), names[r.id]].filter(Boolean).join(' · ');
    const stop = { paused: 'The run paused here and waits for you.', needs_approval: 'Waiting for your decision.', stopped: 'The run was stopped here.', failed: 'The run ended here.' }[req.status];

    let out = null;
    if (sentBack(run)) {
        const target = def?.steps.find((s) => s.id === run.step)?.loop;
        const why = run.findings?.[0] ?? '';
        if (target && !picked(req, target)) out = { text: `Found problems. ${label(target)} is not in this run's phases, so nothing went back: the findings are on the handoff card.`, why, to: null };
        else if (next?.step === 'diagnose') out = { text: `Sent to the ${next.agent_name ?? 'Architect'} to find the root cause (${engine(next)})`, why, to: next.id };
        else if (next) out = { text: `Sent back to ${name(next)} (${engine(next)})`, why, to: next.id };
        else out = { text: `Found problems. ${stop ?? `Going back to ${label(target)}.`}`, why, to: null };
    } else if (run.status === 'failed') {
        const why = run.findings?.[0] ?? '';
        if (next?.step === run.step) out = { text: next.engine !== run.engine ? `Error. ${engine(next)} took over` : 'Error. Ghost tried this step again', why, to: next.id };
        else out = { text: `Error. ${next ? '' : stop ?? 'Ghost tries this step again.'}`.trim(), why, to: null };
    }

    const from = ['succeeded', 'running', 'failed', 'stopped'].includes(run.status) ? sender(runs, i) : null;
    const back = from && from.id !== run.id && run.step !== from.step ? { text: `Came back from ${name(from)}`, why: from.findings?.[0] ?? '', to: from.id } : null;
    return { out, back };
}

/**
 * The return arrows of the pipeline: one per check whose fix step is part of this run.
 * count: times it sent work back. active: its findings are being fixed right now.
 */
export function returnArrows(cards, req) {
    const runs = req?.runs ?? [];
    const at = runs.findIndex((r) => r.status === 'running');
    const source = at >= 0 ? sender(runs, at) : null;
    return cards
        .filter((c) => c.kind === 'step' && c.step.loop && cards.some((t) => t.key === c.step.loop))
        .map((c) => ({
            from: c.key, to: c.step.loop, fromTitle: c.title, toTitle: label(c.step.loop),
            count: runs.filter((r) => r.step === c.key && sentBack(r)).length,
            active: source?.step === c.key && runs[at].step !== c.key,
        }));
}

/** What Ghost does when this step fails: { intro, steps, end }. */
export function failPlan(step, req) {
    const error = 'If the agent hits an error, Ghost tries once more, then pauses and tells you why. Out of quota: another engine takes over, or the run waits for the reset.';
    if (!step.loop) return { intro: error, steps: [], end: '' };
    const target = label(step.loop);
    if (!picked(req, step.loop)) return { intro: `${target} is not picked, so nothing goes back. The findings go on the handoff card.`, steps: [], end: error };
    const asks = step.gate === 'review' && (req.gates?.review ?? true);
    return {
        intro: `${asks ? 'You are asked first. Then the' : 'The'} work goes back to ${target} with the findings, and is checked again:`,
        steps: [
            'Same developer, on a higher tier.',
            'Another engine, deep tier.',
            'The Architect looks for the root cause. It then goes to whoever must fix it: the developer, the check itself, the writer of the requirement, or you.',
            'Another engine again, with the diagnosis.',
        ],
        end: `Still failing: the run pauses and asks you. It never moves on with a failing check. ${error}`,
    };
}
