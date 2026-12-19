<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import ApprovalModal from '../components/ApprovalModal.vue';
import StopButton from '../components/StopButton.vue';
import { useDashboardStore } from '../stores/dashboard';
import { AGENT_NAMES, ENGINE_LABELS, STEP_LABELS } from '../lib/agents';
import { api } from '../lib/api';
import { currentRun, requestElapsed, stepElapsed, tokens } from '../lib/format';
import { stageList, stagesDoneText } from '../lib/stages';

const store = useDashboardStore();
const workflows = ref({});
const selected = ref(null);
const open = ref(null);
const now = ref(Date.now());
const error = ref('');
let tick = null;

const req = computed(() => store.currentRequest);
const def = computed(() => workflows.value[req.value?.workflow ?? req.value?.type]);
const runs = computed(() => req.value?.runs ?? []);
const approvals = computed(() => req.value?.approvals ?? []);
const stories = computed(() => req.value?.stories ?? []);

const GATE_NAMES = { plan: 'Plan approved', architecture: 'Architecture approved', design: 'UI design chosen', environment: 'Environment ready', review: 'Review findings', handoff: 'Ready for you', memory: 'Memory checked' };

const S = {
    done: ['Done', '--green'],
    approved: ['Approved', '--green'],
    running: ['Running', '--info'],
    queued: ['Queued', '--muted'],
    waiting: ['Needs you', '--amber'],
    failed: ['Failed', '--red'],
    stopped: ['Stopped', '--red'],
    skipped: ['Skipped', '--muted'],
    rejected: ['Rejected', '--red'],
};
const tone = (s) => ({ sLabel: S[s][0], sColor: `var(${S[s][1]})`, sBg: `color-mix(in srgb, var(${S[s][1]}) 15%, transparent)` });

const cards = computed(() =>
    stageList(def.value, req.value).map((st) => {
        if (st.kind === 'gate') {
            const title = st.final ? (GATE_NAMES[st.gate] ?? 'Final approval') : (GATE_NAMES[st.gate] ?? st.gate);
            return gateCard(st.key, title, st.approval, st.after, st.status);
        }
        const { step, last } = st;
        const agent = step.agent === 'developer' ? (last?.agent_name ?? 'Backend / Frontend Dev') : AGENT_NAMES[step.agent] ?? step.agent;
        const perStory = step.per_story && stories.value.length > 1;
        const doneStories = new Set(st.runs.filter((r) => r.status === 'succeeded').map((r) => r.story)).size;
        return {
            key: step.id,
            kind: 'step',
            step,
            agent: `${agent}${perStory ? ` × ${stories.value.length} stories` : ''}`,
            title: STEP_LABELS[step.id] ?? step.id,
            engine: last ? `${ENGINE_LABELS[last.engine] ?? last.engine} · ${last.model ?? last.tier ?? ''} (${req.value?.overrides?.engine ? 'switched' : req.value?.engine_mode === 'auto' ? 'auto' : 'manual'})` : st.notPicked ? 'not picked for this request' : step.when ? 'runs only if security-sensitive' : 'router decides',
            artifact: last?.artifact ?? (step.writes ? { adr: '.aiw/adr/NNN-*.md', architecture: '.aiw/architecture.md', onboarding: '.aiw/*.md' }[step.writes] ?? step.writes : 'code (working tree)'),
            status: st.status,
            pct: perStory ? Math.round((doneStories / stories.value.length) * 100) : st.status === 'running' ? 50 : 100,
            showBar: st.status === 'running' || (perStory && doneStories > 0 && doneStories < stories.value.length),
            attempts: st.runs.length,
            last,
            inputs: (step.reads ?? []).join('\n'),
        };
    }),
);

function gateCard(key, title, approval, after, status) {
    const final = key === 'gate-final' && title === 'Ready for you';
    return { key, kind: 'gate', agent: final ? 'You' : 'Approval gate', title, engine: 'You', artifact: final ? (req.value?.suggest_git === false ? 'changes to check' : 'branch, commit and PR suggestions') : approval?.title ?? title.toLowerCase(), status, approval, after, showBar: false, pct: 0, attempts: 0 };
}

const view = computed(() => cards.value.map((c) => ({ ...c, ...tone(c.status), sel: selected.value === c.key, ring: selected.value === c.key ? 'var(--accent)' : 'transparent', opacity: ['queued', 'skipped'].includes(c.status) ? 0.65 : 1 })));
const sel = computed(() => view.value.find((c) => c.key === selected.value) ?? view.value.find((c) => ['running', 'waiting'].includes(c.status)) ?? view.value[0]);

const pending = computed(() => approvals.value.find((a) => a.status === 'pending'));
const runState = computed(() => {
    const s = req.value?.status;
    if (s === 'stopped' || s === 'failed') return tone(s === 'failed' ? 'failed' : 'stopped');
    if (s === 'completed') return { sLabel: 'Complete', sColor: 'var(--green)', sBg: 'color-mix(in srgb, var(--green) 15%, transparent)' };
    if (s === 'paused') return { sLabel: 'Paused', sColor: 'var(--amber)', sBg: 'color-mix(in srgb, var(--amber) 15%, transparent)' };
    if (s === 'needs_approval') return tone('waiting');
    if (s === 'rejected') return tone('rejected');
    return tone(s ? 'running' : 'queued');
});

const totals = computed(() => {
    const tok = runs.value.reduce((n, r) => n + (r.tokens_in ?? 0) + (r.tokens_out ?? 0), 0);
    const filesChanged = new Set();
    for (const e of store.stream) if (e.type === 'diff') for (const f of e.payload?.files ?? []) filesChanged.add(f.path);
    return {
        elapsed: requestElapsed(req.value, now.value),
        step: stepElapsed(currentRun(req.value), now.value),
        done: stagesDoneText(cards.value),
        tokens: tokens(tok),
        budget: req.value?.budget_tokens ? `of ${tokens(req.value.budget_tokens)}` : '',
        stories: stories.value.length ? `${Math.min(req.value.story + 1, stories.value.length)} / ${stories.value.length}` : '—',
    };
});

// Handoff artifacts: every file a step produced, who wrote it and which later steps read it.
const handoffs = computed(() => {
    if (!def.value) return [];
    return cards.value
        .filter((c) => c.kind === 'step')
        .map((c) => {
            const readers = def.value.steps.filter((s) => s.id !== c.key && (s.reads ?? []).some((r) => r === c.step.writes || (r === 'diff' && !c.step.writes) || (r === 'story' && c.step.split_stories) || (r === 'adr' && c.step.writes === 'adr')));
            const status = c.status === 'done' ? ['Delivered', 'var(--green)'] : c.status === 'running' ? ['Writing…', 'var(--info)'] : c.status === 'failed' || c.status === 'stopped' ? [S[c.status][0], 'var(--red)'] : c.status === 'skipped' ? ['Skipped', 'var(--muted)'] : ['Pending', 'var(--muted)'];
            return {
                file: c.last?.artifact ?? (c.step.writes ? c.artifact : `working-tree diff (${c.title.toLowerCase()})`),
                from: c.agent,
                to: readers.length ? [...new Set(readers.map((s) => (s.agent === 'developer' ? 'Devs' : AGENT_NAMES[s.agent])))].join(', ') : 'You',
                status: status[0],
                color: status[1],
            };
        });
});

const columns = computed(() => view.value.map((c, i) => ({ cards: [c], arrow: i < view.value.length - 1 })));

async function decide({ approved, feedback, extra }) {
    await store.decide(open.value, approved, feedback, extra);
    open.value = null;
}

async function rerun() {
    error.value = '';
    try {
        await store.control('message', { text: `Please redo the ${sel.value.title} step.` });
    } catch (e) {
        error.value = e.message;
    }
}

onMounted(async () => {
    if (!store.project) await store.load();
    const list = await api.get('/workflows').catch(() => []);
    workflows.value = Object.fromEntries(list.map((w) => [w.key, w]));
    tick = setInterval(() => (now.value = Date.now()), 1000);
});
onUnmounted(() => clearInterval(tick));
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <div>
            <div v-if="req" style="display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px">
                <span class="chip">{{ store.project?.name }}</span><span class="chip">{{ req.type_label }}</span>
                <span v-if="req.start_branch" class="chip mono" title="Branch when the run started. Ghost never switches branches or commits.">started on {{ req.start_branch }}</span>
                <span v-if="req.phases" class="chip">phases: {{ req.phases.join(', ') }}</span>
                <span class="chip" :style="{ color: runState.sColor, background: runState.sBg, borderColor: 'transparent', fontWeight: 600 }"><span class="dot" :style="{ background: runState.sColor }" />{{ runState.sLabel }}</span>
            </div>
            <PageHeader :title="req?.title ?? 'Workflow'" :sub="req ? 'Each stage hands a file to the next. Click a stage to see what it got and what it produced.' : 'No run yet in this project. Start one from New request.'">
                <template #actions>
                    <template v-if="req && store.isBusy">
                        <button class="btn" type="button" @click="store.togglePause()">{{ store.paused ? 'Resume' : 'Pause' }}</button>
                        <StopButton label="Stop run" />
                    </template>
                    <RouterLink v-if="req" class="btn btn-p" to="/activity">Watch live</RouterLink>
                    <RouterLink v-else class="btn btn-p" to="/">New request</RouterLink>
                </template>
            </PageHeader>
        </div>

        <template v-if="req && def">
            <section aria-label="Run totals" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px">
                <div class="card" style="padding: 12px 16px"><div class="lbl" title="Since the request was sent, including time waiting on you">Total elapsed</div><div class="mono" style="font-size: 22px; font-weight: 600; margin-top: 4px">{{ totals.elapsed }}</div><div v-if="totals.step" class="mono" style="font-size: 12px; color: var(--muted); margin-top: 2px">this step {{ totals.step }}</div></div>
                <div class="card" style="padding: 12px 16px"><div class="lbl">Stages done</div><div style="font-size: 22px; font-weight: 700; margin-top: 4px">{{ totals.done }}</div></div>
                <div class="card" style="padding: 12px 16px">
                    <div class="lbl">Tokens</div>
                    <div class="mono" style="font-size: 22px; font-weight: 600; margin-top: 4px">{{ totals.tokens }} <span style="font-size: 12px; color: var(--muted)">{{ totals.budget }}</span></div>
                </div>
                <RouterLink
                    v-if="stories.length && req"
                    class="card story-link"
                    :to="{ path: `/projects/${req.project_id ?? store.projectId}`, query: { request: req.id }, hash: '#tickets' }"
                    style="padding: 12px 16px; text-decoration: none; color: inherit"
                    title="Open the tickets on the project dashboard"
                >
                    <div class="lbl">Story</div>
                    <div style="font-size: 22px; font-weight: 700; margin-top: 4px">{{ totals.stories }}</div>
                    <div style="font-size: 12px; color: var(--accent); margin-top: 2px">View tickets →</div>
                </RouterLink>
                <div v-else class="card" style="padding: 12px 16px"><div class="lbl">Story</div><div style="font-size: 22px; font-weight: 700; margin-top: 4px">{{ totals.stories }}</div></div>
            </section>

            <section class="card" aria-label="Pipeline" style="padding: 18px 18px 8px">
                <div class="aiw-scroll" style="overflow-x: auto; padding-bottom: 12px">
                    <div style="display: flex; align-items: stretch; gap: 0; min-width: max-content">
                        <template v-for="(col, i) in columns" :key="i">
                            <div style="display: flex; flex-direction: column; justify-content: center; gap: 10px">
                                <button
                                    v-for="c in col.cards"
                                    :key="c.key"
                                    type="button"
                                    :aria-pressed="c.sel"
                                    :style="{ font: 'inherit', textAlign: 'left', cursor: 'pointer', width: '196px', boxSizing: 'border-box', padding: '12px', borderRadius: '12px', background: 'var(--panel2)', color: 'var(--text)', border: `2px solid ${c.ring}`, display: 'flex', flexDirection: 'column', gap: '8px', opacity: c.opacity }"
                                    @click="selected = c.key"
                                >
                                    <span style="display: flex; justify-content: space-between; align-items: center; gap: 6px">
                                        <span :style="{ fontSize: '11px', fontWeight: 700, color: c.sColor, display: 'inline-flex', alignItems: 'center', gap: '5px', textTransform: 'uppercase', letterSpacing: '.04em' }"><span class="dot" :style="{ background: c.sColor }" />{{ c.sLabel }}</span>
                                        <span class="mono" style="font-size: 11px; color: var(--muted)" :title="c.status === 'running' ? 'Time on this step' : 'Step took'">{{ c.last ? stepElapsed(c.last, now) : '' }}</span>
                                    </span>
                                    <span style="font-weight: 600">{{ c.agent }}</span>
                                    <span style="font-size: 12px; color: var(--muted)">{{ c.kind === 'gate' ? c.title : `${c.title} · ${c.engine}` }}</span>
                                    <span class="mono" style="font-size: 11px; color: var(--muted); overflow-wrap: anywhere">→ {{ c.artifact }}</span>
                                    <span v-if="c.showBar" style="display: block; height: 4px; background: var(--border); border-radius: 4px; overflow: hidden">
                                        <span :class="{ spin: c.status === 'running' && c.pct === 50 }" :style="{ display: 'block', height: '4px', width: `${c.pct}%`, background: c.sColor }" />
                                    </span>
                                </button>
                            </div>
                            <div v-if="col.arrow" aria-hidden="true" style="display: flex; align-items: center; padding: 0 6px; color: var(--muted)">
                                <svg width="26" height="14" viewBox="0 0 26 14" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M1 7h22M18 2l5 5-5 5" /></svg>
                            </div>
                        </template>
                    </div>
                </div>
            </section>

            <section v-if="pending" class="card" style="padding: 16px 18px; display: flex; flex-wrap: wrap; gap: 14px; align-items: center; justify-content: space-between; border-color: var(--amber)">
                <div>
                    <div style="font-weight: 600">{{ pending.kind === 'handoff' ? 'Ready for you: Ghost made no commits. Copy the suggested branch, commit and PR text.' : `Approval needed: ${pending.title}` }}</div>
                    <div style="font-size: 13px; color: var(--muted)">{{ pending.details?.split('\n').find((l) => l.trim() && !l.startsWith('#') && !l.startsWith('---'))?.slice(0, 160) }}</div>
                </div>
                <div style="display: flex; gap: 8px">
                    <button v-if="pending.kind === 'handoff'" class="btn btn-p" type="button" @click="open = pending">Open the handoff card</button>
                    <button v-else-if="pending.kind === 'environment'" class="btn btn-p" type="button" @click="open = pending">Set up the environment</button>
                    <button v-else-if="pending.kind === 'design'" class="btn btn-p" type="button" @click="open = pending">Choose a UI design</button>
                    <template v-else>
                        <button class="btn" type="button" @click="open = pending">View details</button>
                        <button v-if="pending.kind !== 'guard'" class="btn btn-p" type="button" @click="store.decide(pending, true)">Approve</button>
                    </template>
                </div>
            </section>

            <div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: flex-start">
                <section v-if="sel" class="card" aria-label="Stage detail" style="flex: 1 1 340px; min-width: 0; padding: 18px; display: flex; flex-direction: column; gap: 14px">
                    <div style="display: flex; justify-content: space-between; gap: 10px; align-items: flex-start">
                        <div><div class="lbl">Stage detail</div><h2 style="margin: 4px 0 0; font-size: 18px">{{ sel.agent }}</h2></div>
                        <span class="chip" :style="{ color: sel.sColor, background: sel.sBg, borderColor: 'transparent', fontWeight: 600 }">{{ sel.sLabel }}</span>
                    </div>
                    <div style="background: var(--panel2); border-radius: 10px; padding: 12px; font-size: 13px">
                        <div style="font-weight: 600">{{ sel.engine }}</div>
                        <div style="color: var(--muted); margin-top: 2px">
                            <template v-if="sel.kind === 'gate'">{{ sel.approval ? (sel.approval.feedback ? `Your note: ${sel.approval.feedback}` : sel.approval.title) : 'Stops here for your approval.' }}</template>
                            <template v-else-if="sel.last">Tier {{ sel.last.tier }}{{ sel.attempts > 1 ? ` · ${sel.attempts} attempts` : '' }}{{ sel.step.other_vendor_than ? ' · reviewer runs on another vendor than the author' : '' }}{{ sel.step.when ? ' · runs only for security-sensitive work' : '' }}</template>
                            <template v-else>Not started. The router picks the engine when the stage starts.</template>
                        </div>
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px">
                        <div><div class="lbl">Received</div><div class="mono" style="font-size: 12px; margin-top: 4px; white-space: pre-line">{{ sel.kind === 'gate' ? 'stage output' : sel.inputs || 'request' }}</div></div>
                        <div><div class="lbl">Produces</div><div class="mono" style="font-size: 12px; margin-top: 4px; overflow-wrap: anywhere">{{ sel.artifact }}</div></div>
                    </div>
                    <p v-if="error" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap">
                        <RouterLink class="btn" :to="sel.last ? `/activity?run=${sel.last.id}` : '/activity'">Open activity log</RouterLink>
                        <button v-if="sel.kind === 'gate' && sel.approval?.status === 'pending'" class="btn btn-p" type="button" @click="open = sel.approval">Review</button>
                        <button v-if="sel.kind === 'step' && store.isBusy" class="btn" type="button" @click="rerun">Ask to redo</button>
                        <RouterLink class="btn" to="/agents">Change engine</RouterLink>
                    </div>
                </section>

                <section class="card" aria-label="Handoff artifacts" style="flex: 2 1 480px; min-width: 0; padding: 18px; display: flex; flex-direction: column; gap: 10px">
                    <div class="lbl">Handoff artifacts</div>
                    <div style="overflow-x: auto">
                        <table style="width: 100%; border-collapse: collapse; font-size: 13px; min-width: 520px">
                            <thead>
                                <tr style="text-align: left; color: var(--muted)"><th style="padding: 8px; font-weight: 600">File</th><th style="padding: 8px; font-weight: 600">From</th><th style="padding: 8px; font-weight: 600">To</th><th style="padding: 8px; font-weight: 600">Status</th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="(h, i) in handoffs" :key="i" style="border-top: 1px solid var(--border)">
                                    <td class="mono" style="padding: 8px; font-size: 12px; overflow-wrap: anywhere">{{ h.file }}</td>
                                    <td style="padding: 8px">{{ h.from }}</td>
                                    <td style="padding: 8px; color: var(--muted)">{{ h.to }}</td>
                                    <td :style="{ padding: '8px', fontWeight: 600, color: h.color, whiteSpace: 'nowrap' }">{{ h.status }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </template>

        <ApprovalModal v-if="open" :approval="open" :decide="decide" @close="open = null" />
    </main>
</template>

<style scoped>
.story-link { transition: border-color 0.15s; }
.story-link:hover, .story-link:focus-visible { border-color: var(--accent); }
</style>
