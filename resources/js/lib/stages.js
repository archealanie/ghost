// A request's stages: its workflow's steps plus the approval gates it stops at, each with a status.
// One place for this, so the Workflow page and the project dashboard count the same "Stages done".

const picked = (req, id) => !req?.phases || req.phases.includes(id);

function stepStatus(def, req, step) {
    const runs = req?.runs ?? [];
    const mine = runs.filter((r) => r.step === step.id);
    const last = mine.at(-1);
    if (!last && !picked(req, step.id)) return { status: 'skipped', runs: mine, notPicked: true };
    if (!last) {
        const idx = def.steps.findIndex((s) => s.id === step.id);
        const laterRan = runs.some((r) => def.steps.findIndex((s) => s.id === r.step) > idx);
        return { status: laterRan && step.when ? 'skipped' : req?.status === 'stopped' ? 'stopped' : 'queued', runs: mine };
    }
    const status = { running: 'running', succeeded: 'done', failed: 'failed', stopped: 'stopped' }[last.status] ?? 'queued';
    return { status, runs: mine, last };
}

function gateStatus(approval) {
    if (!approval) return 'queued';
    if (approval.status === 'pending') return 'waiting';
    return approval.status === 'approved' ? 'approved' : 'rejected';
}

/** @returns {Array<{key, kind: 'step'|'gate', status, step?, runs?, last?, notPicked?, gate?, approval?, after?, final?}>} */
export function stageList(def, req) {
    if (!def || !req) return [];
    const approvals = req.approvals ?? [];
    const out = [];
    for (const step of def.steps) {
        out.push({ key: step.id, kind: 'step', step, ...stepStatus(def, req, step) });
        const gate = step.gate;
        if (gate && picked(req, step.id) && (req.gates?.[gate] ?? true)) {
            const approval = [...approvals].reverse().find((x) => x.kind === gate || (gate === 'review' && ['review', 'loop'].includes(x.kind)));
            out.push({ key: `gate-${step.id}`, kind: 'gate', gate, approval, after: step.id, status: gateStatus(approval) });
        }
    }
    if (def.gate && (req.gates?.[def.gate] ?? true)) {
        const approval = [...approvals].reverse().find((x) => ['final', 'handoff'].includes(x.kind));
        const gate = def.gate === 'merge' ? 'handoff' : def.gate;
        out.push({ key: 'gate-final', kind: 'gate', gate, approval, after: null, final: true, status: gateStatus(approval) });
    }
    return out;
}

export const stageDone = (s) => ['done', 'approved', 'skipped'].includes(s.status);

/** "5 / 11" */
export const stagesDoneText = (list) => `${list.filter(stageDone).length} / ${list.length}`;
