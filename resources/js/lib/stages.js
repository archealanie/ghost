// A request's stages: the workflow steps it uses plus the approval gates it stops at, each with a status.
// Steps you did not pick, and steps or gates the run passed without using, are left out.
// One place for this, so the Live activity page and the project dashboard count the same "Stages done".

import { sentBack } from './routes';

const picked = (req, id) => !req?.phases || req.phases.includes(id);

/** Did any step after this one run already? Then a step or gate without a trace was passed over. */
function laterRan(def, req, step) {
    const at = (id) => def.steps.findIndex((s) => s.id === id);
    return (req.runs ?? []).some((r) => at(r.step) > at(step.id));
}

/** Null when the request does not use this step. */
function stepStatus(def, req, step) {
    const mine = (req.runs ?? []).filter((r) => r.step === step.id);
    const last = mine.at(-1);
    if (!last) {
        if (!picked(req, step.id) || req.status === 'completed' || laterRan(def, req, step)) return null;
        return { status: req.status === 'stopped' ? 'stopped' : 'queued', runs: mine };
    }
    // Its findings are being fixed: the check is not done until it passes.
    if (step.loop && picked(req, step.loop) && sentBack(last) && req.status !== 'completed') return { status: 'sent_back', runs: mine, last };
    const status = { running: 'running', succeeded: 'done', failed: 'failed', stopped: 'stopped' }[last.status] ?? 'queued';
    return { status, runs: mine, last };
}

/** Two steps can share a gate kind (plan and PRD): the approval belongs to the step whose run it was asked after. */
function askedBy(req, approval, step) {
    const run = (req.runs ?? []).find((r) => r.id === approval.agent_run_id);
    return !run || run.step === step.id;
}

function gateStatus(approval) {
    if (!approval) return 'queued';
    if (approval.status === 'pending') return 'waiting';
    return approval.status === 'approved' ? 'approved' : 'rejected';
}

/** @returns {Array<{key, kind: 'step'|'gate', status, step?, runs?, last?, gate?, approval?, after?, final?}>} */
export function stageList(def, req) {
    if (!def || !req) return [];
    const approvals = req.approvals ?? [];
    const out = [];
    for (const step of def.steps) {
        const state = stepStatus(def, req, step);
        if (!state) continue;
        out.push({ key: step.id, kind: 'step', step, ...state });
        const gate = step.gate;
        if (gate && (req.gates?.[gate] ?? true)) {
            const approval = [...approvals].reverse().find((x) => (x.kind === gate || (gate === 'review' && x.kind === 'loop')) && askedBy(req, x, step));
            // A per-story gate can still come up for the next story.
            if (!approval && (req.status === 'completed' || (!step.per_story && laterRan(def, req, step)))) continue;
            out.push({ key: `gate-${step.id}`, kind: 'gate', gate, approval, after: step.id, status: gateStatus(approval) });
        }
    }
    if (def.gate && (req.gates?.[def.gate] ?? true)) {
        const approval = [...approvals].reverse().find((x) => ['final', 'handoff'].includes(x.kind));
        const gate = def.gate === 'merge' ? 'handoff' : def.gate;
        // Without git suggestions there is no handoff card: the run just finishes.
        const comes = req.status !== 'completed' && !(gate === 'handoff' && req.suggest_git === false);
        if (approval || comes) out.push({ key: 'gate-final', kind: 'gate', gate, approval, after: null, final: true, status: gateStatus(approval) });
    }
    return out;
}

export const stageDone = (s) => ['done', 'approved'].includes(s.status);

/** "5 / 11" */
export const stagesDoneText = (list) => `${list.filter(stageDone).length} / ${list.length}`;
