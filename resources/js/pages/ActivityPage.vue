<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import PageHeader from '../components/PageHeader.vue';
import ApprovalModal from '../components/ApprovalModal.vue';
import RunControls from '../components/RunControls.vue';
import RunPipeline from '../components/RunPipeline.vue';
import StopButton from '../components/StopButton.vue';
import StoppedRunCard from '../components/StoppedRunCard.vue';
import StreamEvents from '../components/StreamEvents.vue';
import { tone, useStageCards } from '../composables/useStageCards';
import { useDashboardStore } from '../stores/dashboard';
import { ENGINE_LABELS, STEP_LABELS } from '../lib/agents';
import { api } from '../lib/api';
import { currentRun, requestElapsed, stepElapsed, tokens } from '../lib/format';
import { failPlan, returnArrows, routeOf, runNames, sentBack } from '../lib/routes';
import { stagesDoneText } from '../lib/stages';

const store = useDashboardStore();
const route = useRoute();

const workflows = ref({});
const ready = ref(false);
const error = ref('');
const now = ref(Date.now());
let tick = null;

// ---------- which request: ?request=43 or ?run=191 (an agent run in it), else the project's current one ----------
const other = ref(null); // a request that is not the project's current one, loaded for viewing only
const wanted = ref(null);
const req = computed(() => (!wanted.value || wanted.value === store.currentRequest?.id ? store.currentRequest : other.value));
const isCurrent = computed(() => !!req.value && req.value.id === store.currentRequest?.id);
const active = computed(() => isCurrent.value && store.isBusy);

// What you clicked: { key: stage, runId }. Null = follow the agent that is working now.
const picked = ref(null);

let opening = 0;
async function open() {
    const turn = ++opening;
    error.value = '';
    picked.value = null;
    const runId = Number(route.query.run) || null;
    let id = Number(route.query.request) || null;
    try {
        if (!id && runId) id = (await api.get(`/runs/${runId}`)).run.work_request_id;
        if (id && id !== store.currentRequest?.id) {
            const full = await api.get(`/requests/${id}`);
            if (turn !== opening) return;
            if (full.project_id !== store.projectId) await store.selectProject(full.project_id);
            other.value = full;
        }
        if (turn !== opening) return;
        wanted.value = id;
        if (runId) picked.value = { key: null, runId };
    } catch (e) {
        if (turn !== opening) return;
        wanted.value = id;
        other.value = null;
        error.value = `Could not open ${id ? `run #${id}` : 'this run'}: ${e.message}`;
    }
}
watch(() => [route.query.request, route.query.run], () => route.name === 'activity' && open());
// The request you are looking at stopped being the current one (a new one started): keep showing it.
watch(
    () => store.currentRequest,
    (cur, old) => {
        if (wanted.value && old?.id === wanted.value && cur?.id !== wanted.value) other.value = old;
    },
);

const def = computed(() => workflows.value[req.value?.workflow ?? req.value?.type]);
const runs = computed(() => req.value?.runs ?? []);
const { stories, cards, stageOfRun, handoffs } = useStageCards(req, def);

// ---------- stage and log ----------
const waitingCard = computed(() => (active.value ? cards.value.find((c) => c.status === 'waiting') : null));
const stageKey = computed(() => {
    if (picked.value) return picked.value.key ?? stageOfRun.value[picked.value.runId] ?? null;
    if (waitingCard.value) return waitingCard.value.key;
    return stageOfRun.value[(currentRun(req.value) ?? runs.value.at(-1))?.id] ?? cards.value[0]?.key ?? null;
});
const sel = computed(() => cards.value.find((c) => c.key === stageKey.value) ?? null);
// Without a pipeline (a question, onboarding) every agent run is listed.
const stageRuns = computed(() => (sel.value ? runs.value.filter((r) => stageOfRun.value[r.id] === sel.value.key) : runs.value));
const run = computed(() => stageRuns.value.find((r) => r.id === picked.value?.runId) ?? currentRun({ runs: stageRuns.value }) ?? stageRuns.value.at(-1) ?? null);
const runId = computed(() => run.value?.id ?? null);

const attempts = computed(() => {
    const names = runNames(runs.value);
    return stageRuns.value.map((r) => ({
        id: r.id,
        name: [r.step !== sel.value?.key && (STEP_LABELS[r.step] ?? r.step), names[r.id]].filter(Boolean).join(' · ') || 'First try',
        engine: ENGINE_LABELS[r.engine] ?? r.engine,
        status: sentBack(r) ? 'sent back' : r.status,
    }));
});
const dot = (s) => ({ running: 'var(--info)', failed: 'var(--red)', succeeded: 'var(--green)', 'sent back': 'var(--amber)' })[s] ?? 'var(--muted)';

// When an agent fails: where this run's work went, and what happens if this stage fails.
const returns = computed(() => returnArrows(cards.value, req.value));
const runRoute = computed(() => routeOf(req.value, def.value, runId.value));
const plan = computed(() => (sel.value?.kind === 'step' ? failPlan(sel.value.step, req.value) : null));
const openRun = (id) => (picked.value = { key: null, runId: id });

const selectStage = (c) => (picked.value = { key: c.key, runId: null });
const selectRun = (id) => (picked.value = { key: stageKey.value, runId: id });

const loaded = ref({ id: null, events: [] });
async function loadLog(id) {
    loaded.value = { id, events: [] };
    if (!id) return;
    const data = await api.get(`/runs/${id}`).catch(() => null);
    if (data && runId.value === id) loaded.value = { id, events: data.events };
}
watch(runId, loadLog, { immediate: true });

const filter = ref('all');
const follow = ref(true);
const feed = ref(null);
const sent = ref([]);
const note = ref('');

// Loaded log plus live events from Reverb for this run.
const events = computed(() => {
    const seen = new Set();
    const all = [...loaded.value.events, ...store.stream.filter((e) => e.run_id === runId.value)].filter((e) => !seen.has(e.id) && seen.add(e.id));
    return all.concat(sent.value.filter((m) => m.run_id === runId.value));
});
const KIND = { message: 'msg', tool: 'tool', command: 'cmd', diff: 'diff', you: 'msg', status: 'msg', usage: 'other', error: 'msg', log: 'other' };
const shown = computed(() => (filter.value === 'all' ? events.value : events.value.filter((e) => KIND[e.type] === filter.value)));
const count = (k) => events.value.filter((e) => KIND[e.type] === k).length;
const filters = computed(() => [
    ['all', 'All', events.value.length],
    ['msg', 'Messages', count('msg')],
    ['tool', 'Tool calls', count('tool')],
    ['cmd', 'Commands', count('cmd')],
    ['diff', 'Diffs', count('diff')],
]);
const files = computed(() => {
    const map = {};
    for (const e of events.value.filter((x) => x.type === 'diff')) for (const f of e.payload?.files ?? []) map[f.path] = Math.max(map[f.path] ?? 0, f.added ?? 0);
    return Object.entries(map).map(([name, add]) => ({ name, add }));
});
const toolCount = computed(() => count('tool') + count('cmd') + count('diff'));
const live = computed(() => run.value?.status === 'running');

watch(
    () => events.value.length,
    async () => {
        if (!follow.value || !live.value) return;
        await nextTick();
        if (feed.value) feed.value.scrollTop = feed.value.scrollHeight;
    },
);

// ---------- the whole run ----------
const pending = computed(() => (req.value?.approvals ?? []).find((a) => a.status === 'pending'));
const runState = computed(() => {
    const s = req.value?.status;
    if (s === 'waiting') return { ...tone('queued'), sLabel: 'Queued by you' };
    if (active.value && req.value.pause_requested && s !== 'paused') return { ...tone('paused'), sLabel: 'Pausing after this step' };
    return tone(s === 'needs_approval' ? 'waiting' : s);
});
const totals = computed(() => {
    const sum = (key) => runs.value.reduce((n, r) => n + (r[key] ?? 0), 0);
    return {
        elapsed: requestElapsed(req.value, now.value),
        step: stepElapsed(currentRun(req.value), now.value),
        done: cards.value.length ? stagesDoneText(cards.value) : '—',
        tokens: tokens(sum('tokens_in') + sum('tokens_out')),
        inOut: `in ${tokens(sum('tokens_in'))} · out ${tokens(sum('tokens_out'))}`,
        budget: req.value?.budget_tokens ? `of ${tokens(req.value.budget_tokens)}` : '',
        stories: stories.value.length ? `${Math.min(req.value.story + 1, stories.value.length)} / ${stories.value.length}` : '—',
    };
});

// ---------- actions (only on the project's current request) ----------
const approval = ref(null);
async function attempt(fn) {
    error.value = '';
    try {
        await fn();
    } catch (e) {
        error.value = e.message;
    }
}
async function decide({ approved, feedback, extra }) {
    await store.decide(approval.value, approved, feedback, extra);
    approval.value = null;
}
const approve = () => attempt(() => store.decide(pending.value, true));
const redo = () => attempt(() => store.control('message', { text: `Please redo the ${sel.value.title} step.` }));
const sendNote = () =>
    attempt(async () => {
        const text = note.value.trim();
        if (!text || !active.value) return;
        await store.control('message', { text });
        sent.value.push({ id: `you-${Date.now()}`, run_id: runId.value, type: 'you', payload: { text }, created_at: new Date().toISOString() });
        note.value = '';
    });

// The stages need the workflow definitions; the run and its log show without waiting for them.
const stagesState = ref('loading'); // loading | ok | failed
async function loadWorkflows() {
    stagesState.value = 'loading';
    for (let attempt = 1; attempt <= 3 && !gone; attempt++) {
        try {
            workflows.value = Object.fromEntries((await api.get('/workflows')).map((w) => [w.key, w]));
            stagesState.value = 'ok';
            return;
        } catch {
            if (attempt < 3) await new Promise((r) => setTimeout(r, 1500 * attempt));
        }
    }
    stagesState.value = 'failed';
}

// A failed first load must never leave the page blank: it says what went wrong and offers a retry.
const loadFailed = ref(false);
let gone = false;
async function start() {
    ready.value = false;
    loadFailed.value = false;
    try {
        if (!store.project) await store.load();
        await open();
    } catch (e) {
        loadFailed.value = true;
        error.value = `Could not load this page: ${e.message}`;
    } finally {
        ready.value = true;
    }
}

onMounted(() => {
    tick = setInterval(() => (now.value = Date.now()), 1000);
    loadWorkflows();
    start();
});
onUnmounted(() => {
    gone = true;
    clearInterval(tick);
});
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <div>
            <div v-if="req" style="display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 8px">
                <span class="chip">{{ store.project?.name }}</span><span class="chip">#{{ req.id }}</span><span class="chip">{{ req.type_label }}</span>
                <span v-if="req.start_branch" class="chip mono" title="Branch when the run started. Ghost never switches branches or commits.">started on {{ req.start_branch }}</span>
                <span class="chip" :style="{ color: runState.sColor, background: runState.sBg, borderColor: 'transparent', fontWeight: 600 }"><span class="dot" :style="{ background: runState.sColor }" />{{ runState.sLabel }}</span>
            </div>
            <PageHeader :title="req?.title ?? 'Live activity'" :sub="req ? 'Click a stage to see everything its agent said and did.' : ready && !error ? 'No run yet in this project. Start one from New request.' : ''">
                <template #actions>
                    <template v-if="active">
                        <button class="btn" type="button" @click="attempt(store.togglePause)">{{ store.paused ? 'Resume' : 'Pause' }}</button>
                        <StopButton label="Stop run" @error="(e) => (error = e.message)" />
                    </template>
                    <RouterLink v-if="ready && !req" class="btn btn-p" to="/">New request</RouterLink>
                    <button v-if="isCurrent" class="btn" type="button" @click="store.liveFull = true">Full screen</button>
                </template>
            </PageHeader>
        </div>

        <div v-if="error" role="alert" style="display: flex; align-items: center; gap: 12px; color: var(--red); font-size: 13px">
            <span>{{ error }}</span>
            <button v-if="loadFailed" class="btn" type="button" style="min-height: 32px" @click="start">Try again</button>
        </div>
        <p v-if="!ready" role="status" style="margin: 0; color: var(--muted); font-size: 13px">Loading the run…</p>

        <div v-if="ready && !isCurrent && store.isBusy" class="card" style="padding: 10px 16px; display: flex; align-items: center; justify-content: space-between; gap: 12px; font-size: 13px">
            <span>You are looking at an older run. #{{ store.currentRequest.id }} “{{ store.currentRequest.title }}” is in progress now.</span>
            <RouterLink class="btn" to="/activity" style="flex: none">Show it</RouterLink>
        </div>

        <template v-if="ready && req">
            <section aria-label="Run totals" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px">
                <div class="card" style="padding: 12px 16px"><div class="lbl" title="Since the request was sent, including time waiting on you">Total elapsed</div><div class="mono" style="font-size: 22px; font-weight: 600; margin-top: 4px">{{ totals.elapsed }}</div><div v-if="totals.step" class="mono" style="font-size: 12px; color: var(--muted); margin-top: 2px">this step {{ totals.step }}</div></div>
                <div class="card" style="padding: 12px 16px"><div class="lbl">Stages done</div><div style="font-size: 22px; font-weight: 700; margin-top: 4px">{{ totals.done }}</div></div>
                <div class="card" style="padding: 12px 16px">
                    <div class="lbl">Tokens</div>
                    <div class="mono" style="font-size: 22px; font-weight: 600; margin-top: 4px">{{ totals.tokens }} <span style="font-size: 12px; color: var(--muted)">{{ totals.budget }}</span></div>
                    <div class="mono" style="font-size: 12px; color: var(--muted); margin-top: 2px">{{ totals.inOut }}</div>
                </div>
                <RouterLink
                    v-if="stories.length"
                    class="card story-link"
                    :to="{ path: `/projects/${req.project_id ?? store.projectId}`, query: { request: req.id }, hash: '#tickets' }"
                    style="padding: 12px 16px; text-decoration: none; color: inherit"
                    title="Open the tickets on the project dashboard"
                >
                    <div class="lbl">Story</div>
                    <div style="font-size: 22px; font-weight: 700; margin-top: 4px">{{ totals.stories }}</div>
                    <div style="font-size: 12px; color: var(--accent); margin-top: 2px">View tickets →</div>
                </RouterLink>
            </section>

            <section v-if="pending && active" class="card" aria-label="Needs you" style="padding: 16px 18px; display: flex; flex-wrap: wrap; gap: 14px; align-items: center; justify-content: space-between; border-color: var(--amber)">
                <div>
                    <div style="font-weight: 600">{{ pending.kind === 'handoff' ? 'Ready for you: Ghost made no commits. Copy the suggested branch, commit and PR text.' : `Approval needed: ${pending.title}` }}</div>
                    <div style="font-size: 13px; color: var(--muted)">{{ pending.details?.split('\n').find((l) => l.trim() && !l.startsWith('#') && !l.startsWith('---'))?.slice(0, 160) }}</div>
                </div>
                <div style="display: flex; gap: 8px">
                    <button v-if="pending.kind === 'handoff'" class="btn btn-p" type="button" @click="approval = pending">Open the handoff card</button>
                    <button v-else-if="pending.kind === 'environment'" class="btn btn-p" type="button" @click="approval = pending">Set up the environment</button>
                    <button v-else-if="pending.kind === 'design'" class="btn btn-p" type="button" @click="approval = pending">Choose a UI design</button>
                    <template v-else>
                        <button class="btn" type="button" @click="approval = pending">View details</button>
                        <button v-if="pending.kind !== 'guard'" class="btn btn-p" type="button" @click="approve">Approve</button>
                    </template>
                </div>
            </section>

            <p v-if="stagesState === 'loading'" role="status" style="margin: 0; color: var(--muted); font-size: 13px">Loading the stages…</p>
            <div v-else-if="stagesState === 'failed'" role="alert" style="display: flex; align-items: center; gap: 12px; font-size: 13px; color: var(--red)">
                <span>Could not load the stages. The log below still works.</span>
                <button class="btn" type="button" style="min-height: 32px" @click="loadWorkflows">Try again</button>
            </div>
            <RunPipeline v-if="cards.length" :cards="cards" :selected="stageKey" :now="now" :returns="returns" @select="selectStage" />

            <div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: flex-start">
                <!-- An approval gate has no log: show what was asked and what you answered. -->
                <section v-if="sel?.kind === 'gate'" class="card" aria-label="Approval" style="flex: 999 1 560px; min-width: 0; padding: 18px; display: flex; flex-direction: column; gap: 12px">
                    <div style="display: flex; justify-content: space-between; gap: 10px; align-items: center">
                        <h2 style="margin: 0; font-size: 16px">{{ sel.approval?.title ?? sel.title }}</h2>
                        <span class="chip" :style="{ color: sel.sColor, background: sel.sBg, borderColor: 'transparent', fontWeight: 600 }">{{ sel.sLabel }}</span>
                    </div>
                    <p v-if="!sel.approval" style="margin: 0; color: var(--muted); font-size: 13px">The run stops here for your approval.</p>
                    <p v-if="sel.approval?.feedback" style="margin: 0; font-size: 13px"><span style="font-weight: 600">Your note:</span> {{ sel.approval.feedback }}</p>
                    <pre v-if="sel.approval?.details" class="mono aiw-scroll" style="margin: 0; padding: 14px; max-height: 560px; overflow: auto; font-size: 12.5px; line-height: 1.55; white-space: pre-wrap; overflow-wrap: anywhere; background: var(--bg); border-radius: 10px">{{ sel.approval.details }}</pre>
                </section>

                <section v-else class="card" aria-label="Activity log" style="flex: 999 1 560px; min-width: 0; display: flex; flex-direction: column; overflow: hidden">
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 16px; border-bottom: 1px solid var(--border)">
                        <h2 style="margin: 0; font-size: 15px">{{ STEP_LABELS[run?.step] ?? sel?.title ?? 'Log' }}<span v-if="run" style="font-weight: 400; color: var(--muted)"> · {{ run.agent_name }}</span></h2>
                        <button v-if="picked && active" class="btn" type="button" style="min-height: 30px; padding: 0 10px; font-size: 12px" @click="picked = null">Back to live</button>
                    </div>
                    <div v-if="attempts.length > 1" role="group" aria-label="Agent runs in this stage" class="aiw-scroll" style="display: flex; gap: 6px; flex-wrap: wrap; max-height: 112px; overflow-y: auto; padding: 10px 16px; border-bottom: 1px solid var(--border)">
                        <button
                            v-for="a in attempts"
                            :key="a.id"
                            type="button"
                            :aria-pressed="a.id === runId"
                            :style="{ font: 'inherit', fontSize: '12px', cursor: 'pointer', minHeight: '30px', padding: '0 10px', borderRadius: '8px', border: `1px solid ${a.id === runId ? 'var(--accent)' : 'var(--border)'}`, background: a.id === runId ? 'var(--panel2)' : 'transparent', color: 'var(--text)', display: 'inline-flex', alignItems: 'center', gap: '6px' }"
                            @click="selectRun(a.id)"
                        >
                            <span class="dot" :title="a.status" :style="{ background: dot(a.status) }" />{{ a.name }}<span style="color: var(--muted)">{{ a.engine }}</span>
                        </button>
                    </div>
                    <template v-for="[side, r] in [['back', runRoute.back], ['out', runRoute.out]]" :key="side">
                        <div v-if="r" :data-route="side" style="padding: 10px 16px; border-bottom: 1px solid var(--border); display: flex; gap: 10px; align-items: flex-start; font-size: 13px; background: color-mix(in srgb, var(--amber) 9%, transparent)">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--amber)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex: none; margin-top: 2px"><path d="M9 14L4 9l5-5M4 9h10a6 6 0 0 1 0 12h-3" /></svg>
                            <div style="min-width: 0; flex: 1">
                                <div style="font-weight: 600">{{ r.text }}</div>
                                <div v-if="r.why" style="color: var(--muted); margin-top: 2px; overflow-wrap: anywhere">{{ r.why }}</div>
                            </div>
                            <button v-if="r.to" class="btn" type="button" style="flex: none; min-height: 30px; padding: 0 10px; font-size: 12px" @click="openRun(r.to)">{{ side === 'out' ? 'See next' : 'See check' }}</button>
                        </div>
                    </template>
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 10px 16px; border-bottom: 1px solid var(--border)">
                        <div role="group" aria-label="Filter" style="display: flex; gap: 6px; flex-wrap: wrap">
                            <button
                                v-for="[id, label, n] in filters"
                                :key="id"
                                type="button"
                                :aria-pressed="filter === id"
                                :style="{ font: 'inherit', fontSize: '12px', fontWeight: 600, cursor: 'pointer', minHeight: '32px', padding: '0 12px', borderRadius: '999px', border: '1px solid var(--border)', background: filter === id ? 'var(--accent)' : 'var(--panel2)', color: filter === id ? 'var(--accentText)' : 'var(--muted)' }"
                                @click="filter = id"
                            >
                                {{ label }} {{ n }}
                            </button>
                        </div>
                        <label v-if="live" style="display: flex; gap: 8px; align-items: center; font-size: 12px; color: var(--muted); cursor: pointer"><input v-model="follow" type="checkbox" style="width: 16px; height: 16px; padding: 0" />Follow output</label>
                    </div>
                    <div ref="feed" class="aiw-scroll" aria-live="polite" style="height: 560px; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 12px; background: var(--bg)">
                        <StreamEvents :events="shown" />
                        <div v-if="live" style="display: flex; gap: 12px; align-items: center; color: var(--muted); font-size: 13px">
                            <span style="width: 58px" /><span class="dot spin" style="background: var(--info)" />{{ run.agent_name }} is working…
                        </div>
                        <div v-if="!shown.length && !live" style="color: var(--muted); font-size: 13px">{{ run ? 'Nothing to show for this filter yet.' : 'This stage has not started.' }}</div>
                        <!-- Where the run ended: what it changed, right after its last step. -->
                        <StoppedRunCard v-if="req.status === 'stopped' && (!run || runId === runs.at(-1)?.id)" :request="req" style="flex: none" />
                    </div>
                    <form v-if="active" style="border-top: 1px solid var(--border); padding: 12px 16px; display: flex; gap: 8px; flex-wrap: wrap; align-items: center" @submit.prevent="sendNote">
                        <label for="note" class="sr-only">Message to the agent</label>
                        <input id="note" v-model="note" placeholder="Step in: give the agent a note, correction or new constraint…" style="flex: 1 1 300px" />
                        <button class="btn btn-p" type="submit" :disabled="!note.trim()">Send to agent</button>
                    </form>
                </section>

                <aside style="flex: 1 1 300px; min-width: 0; display: flex; flex-direction: column; gap: 16px">
                    <RunControls v-if="active" />

                    <section class="card" aria-label="Stage detail" style="padding: 16px; display: flex; flex-direction: column; gap: 12px">
                        <div style="display: flex; justify-content: space-between; gap: 10px; align-items: flex-start">
                            <div><div class="lbl">Stage detail</div><div style="margin-top: 4px; font-weight: 600; font-size: 16px">{{ run?.agent_name ?? sel?.agent ?? '—' }}</div></div>
                            <span v-if="sel" class="chip" :style="{ color: sel.sColor, background: sel.sBg, borderColor: 'transparent', fontWeight: 600 }">{{ sel.sLabel }}</span>
                        </div>
                        <template v-if="run">
                            <div style="font-size: 13px; color: var(--muted)">{{ ENGINE_LABELS[run.engine] ?? run.engine }}{{ run.model ? ` · ${run.model}` : '' }} · tier {{ run.tier ?? 'standard' }}{{ sel?.step?.other_vendor_than ? ' · reviewer runs on another vendor than the author' : '' }}</div>
                            <div style="display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px">
                                <div><div class="lbl">In</div><div class="mono" style="font-weight: 600">{{ tokens(run.tokens_in) }}</div></div>
                                <div><div class="lbl">Out</div><div class="mono" style="font-weight: 600">{{ tokens(run.tokens_out) }}</div></div>
                                <div><div class="lbl">Cost</div><div class="mono" style="font-weight: 600">{{ Number(run.cost_usd) ? `$${Number(run.cost_usd).toFixed(2)}` : '—' }}</div></div>
                            </div>
                            <div style="display: flex; justify-content: space-between; font-size: 13px"><span style="color: var(--muted)">Tool calls</span><span class="mono" style="font-weight: 600">{{ toolCount }}</span></div>
                            <div style="display: flex; justify-content: space-between; font-size: 13px"><span style="color: var(--muted)">Elapsed</span><span class="mono" style="font-weight: 600">{{ stepElapsed(run, now) || '—' }}</span></div>
                        </template>
                        <div v-else-if="sel?.kind === 'step'" style="font-size: 13px; color: var(--muted)">Not started. The router picks the engine when the stage starts.</div>
                        <div v-if="sel" style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px">
                            <div><div class="lbl">Received</div><div class="mono" style="font-size: 12px; margin-top: 4px; white-space: pre-line; overflow-wrap: anywhere">{{ sel.kind === 'gate' ? 'stage output' : sel.inputs || 'request' }}</div></div>
                            <div><div class="lbl">Produces</div><div class="mono" style="font-size: 12px; margin-top: 4px; overflow-wrap: anywhere">{{ run?.artifact ?? sel.artifact }}</div></div>
                        </div>
                        <details v-if="plan" :open="active" style="font-size: 13px; border-top: 1px solid var(--border); padding-top: 12px">
                            <summary style="cursor: pointer; font-weight: 600">If this stage fails</summary>
                            <p style="margin: 8px 0 0; color: var(--muted)">{{ plan.intro }}</p>
                            <ol v-if="plan.steps.length" style="margin: 8px 0 0; padding-left: 20px; display: flex; flex-direction: column; gap: 4px; list-style: decimal">
                                <li v-for="s in plan.steps" :key="s">{{ s }}</li>
                            </ol>
                            <p v-if="plan.end" style="margin: 8px 0 0; color: var(--muted)">{{ plan.end }}</p>
                        </details>
                        <div v-if="active" style="display: flex; gap: 8px; flex-wrap: wrap">
                            <button v-if="sel?.approval?.status === 'pending'" class="btn btn-p" type="button" @click="approval = sel.approval">Review</button>
                            <button v-if="sel?.kind === 'step'" class="btn" type="button" @click="redo">Ask to redo</button>
                            <RouterLink class="btn" to="/agents">Change engine</RouterLink>
                        </div>
                    </section>

                    <section v-if="files.length" class="card" aria-label="Files touched" style="padding: 16px; display: flex; flex-direction: column; gap: 8px">
                        <div class="lbl">Files touched · {{ files.length }}</div>
                        <div class="aiw-scroll" style="max-height: 300px; overflow-y: auto; display: flex; flex-direction: column; gap: 8px">
                            <div v-for="f in files" :key="f.name" style="display: flex; justify-content: space-between; gap: 8px; font-size: 12px">
                                <span class="mono" style="overflow-wrap: anywhere">{{ f.name }}</span><span class="mono" style="color: var(--green); white-space: nowrap">+{{ f.add }}</span>
                            </div>
                        </div>
                    </section>
                </aside>
            </div>

            <section v-if="handoffs.length" class="card" aria-label="Handoff artifacts" style="padding: 18px; display: flex; flex-direction: column; gap: 10px">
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
        </template>

        <ApprovalModal v-if="approval" :approval="approval" :decide="decide" @close="approval = null" />
    </main>
</template>

<style scoped>
.story-link { transition: border-color 0.15s; }
.story-link:hover, .story-link:focus-visible { border-color: var(--accent); }
</style>
