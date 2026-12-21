<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useDashboardStore } from '../stores/dashboard';
import { api } from '../lib/api';
import { ago, TZ } from '../lib/format';
import { stageList, stagesDoneText } from '../lib/stages';
import { ENGINE_LABELS, STEP_LABELS, TYPES } from '../lib/agents';
import PageHeader from '../components/PageHeader.vue';
import BackLink from '../components/BackLink.vue';

const store = useDashboardStore();
const route = useRoute();
const router = useRouter();

const RANGES = [
    { days: 7, label: '7 days' },
    { days: 30, label: '30 days' },
    { days: 90, label: '90 days' },
    { days: null, label: 'All time' },
];

const id = computed(() => Number(route.params.id));
const days = computed(() => (route.query.days === 'all' ? null : Number(route.query.days) || 30));
const requestId = computed(() => Number(route.query.request) || null);
const data = ref(null);
const error = ref('');
const loading = ref(false);
const showTable = ref(false);

let scrolled = false;
async function load() {
    if (!id.value) return;
    loading.value = true;
    error.value = '';
    try {
        const q = new URLSearchParams();
        if (days.value) q.set('days', days.value);
        if (requestId.value) q.set('request', requestId.value);
        data.value = await api.get(`/projects/${id.value}/stats${q.size ? `?${q}` : ''}`);
        if (route.hash === '#tickets' && !scrolled) {
            scrolled = true;
            await nextTick();
            document.getElementById('tickets')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

function setRange(d) {
    router.replace({ query: { ...route.query, days: d ?? 'all' } });
}

async function go(to) {
    if (store.projectId !== id.value) await store.selectProject(id.value);
    router.push(to);
}

// Remove: asked here first; refused while a run of the project is in progress. The folder stays on disk.
const removing = ref(false);
const removeError = ref('');
const removeBusy = ref(false);
async function confirmRemove() {
    removeBusy.value = true;
    removeError.value = '';
    try {
        await store.removeProject(id.value);
        router.replace('/projects');
    } catch (e) {
        removeError.value = e.message;
    } finally {
        removeBusy.value = false;
    }
}

// Keep the sidebar's current project in step with the dashboard being viewed.
onMounted(async () => {
    if (id.value && store.projectId !== id.value) store.selectProject(id.value);
    await load();
});
watch([id, days, requestId], load);

// ---------- tickets (stories of one request) ----------
const TICKET = {
    done: ['Done', 'var(--green)'],
    in_progress: ['In progress', 'var(--info)'],
    waiting: ['Waiting on you', 'var(--amber)'],
    paused: ['Paused', 'var(--amber)'],
    failed: ['Failed', 'var(--red)'],
    stopped: ['Stopped', 'var(--muted)'],
    todo: ['To do', 'var(--muted)'],
};
const RESULT = {
    pass: ['Review passed', 'var(--green)'],
    changes: ['Changes asked', 'var(--amber)'],
    tests_pass: ['Tests passed', 'var(--green)'],
    tests_fail: ['Tests failed', 'var(--red)'],
};
const tickets = computed(() => data.value?.tickets ?? { request: null, stories: [], choices: [] });
const ticketFilter = ref('all');
const TICKET_FILTERS = [
    ['all', 'All'],
    ['open', 'Open'],
    ['done', 'Done'],
    ['bugs', 'With bugs'],
];
const shownTickets = computed(() =>
    tickets.value.stories.filter((t) =>
        ticketFilter.value === 'all' ? true : ticketFilter.value === 'done' ? t.state === 'done' : ticketFilter.value === 'bugs' ? t.bugs > 0 : t.state !== 'done',
    ),
);
const ticketBar = computed(() => {
    const c = tickets.value.counts;
    if (!c?.total) return [];
    return [
        ['done', c.done, 'st-good', 'Done'],
        ['in_progress', c.in_progress, 'st-info', 'In progress'],
        ['todo', c.todo, 'st-muted', 'To do'],
    ]
        .filter(([, n]) => n > 0)
        .map(([key, n, cls, label]) => ({ key, n, cls, label, pct: (n / c.total) * 100 }));
});
function pickRequest(e) {
    router.replace({ query: { ...route.query, request: e.target.value || undefined }, hash: '#tickets' });
}

// Three views of the same tickets: list (overview), board (by state), and one story (drill-down).
const view = computed(() => (route.query.view === 'board' ? 'board' : 'list'));
function setView(v) {
    router.replace({ query: { ...route.query, view: v === 'list' ? undefined : v } });
}
const storyN = computed(() => Number(route.query.story) || null);
// Keeps the request in the link: a new request must not swap the story you are reading.
const storyTo = (n) => ({ query: { ...route.query, request: tickets.value.request?.id, story: n } });
// Only these types split into tickets, in their planning step.
const splits = computed(() => ['new_project', 'feature'].includes(tickets.value.request?.type) && ['queued', 'running', 'needs_approval', 'paused'].includes(tickets.value.request?.status));
const lastWithTickets = computed(() => tickets.value.choices.find((c) => c.tickets && c.id !== tickets.value.request?.id) ?? null);
const backTo = computed(() => {
    const { story, ...rest } = route.query;
    return { query: rest, hash: '#tickets' };
});

const BOARD = [
    { key: 'todo', label: 'To do', states: ['todo'], color: 'var(--muted)', empty: 'Nothing waiting to start' },
    { key: 'building', label: 'Building', states: ['in_progress'], color: 'var(--info)', empty: 'Nothing building now' },
    { key: 'attention', label: 'Needs attention', states: ['waiting', 'paused', 'failed', 'stopped'], color: 'var(--amber)', empty: 'Nothing stuck' },
    { key: 'done', label: 'Done', states: ['done'], color: 'var(--green)', empty: 'Nothing done yet' },
];
const columns = computed(() =>
    BOARD.map((c) => ({ ...c, items: tickets.value.stories.filter((t) => c.states.includes(t.state)).sort((x, y) => (c.key === 'done' ? y.n - x.n : x.n - y.n)) })),
);

const story = computed(() => tickets.value.stories.find((t) => t.n === storyN.value) ?? null);
const storyIndex = computed(() => tickets.value.stories.findIndex((t) => t.n === storyN.value));
const prevStory = computed(() => tickets.value.stories[storyIndex.value - 1] ?? null);
const nextStory = computed(() => tickets.value.stories[storyIndex.value + 1] ?? null);

// Where the story is in its checks: build, review, tests, security.
function stepsOf(t) {
    const verdict = { pass: ['Passed', 'good'], changes: ['Changes asked', 'bad'], tests_pass: ['Passed', 'good'], tests_fail: ['Failed', 'bad'] };
    const now = (step) => t.state === 'in_progress' && t.step === step;
    const out = (step, v, notRun = 'Not run yet') => (now(step) ? ['Running now', 'now'] : v ? (verdict[v] ?? [v, 'muted']) : [notRun, 'muted']);
    return [
        { key: 'build', name: 'Build', v: now('implement') ? ['Running now', 'now'] : t.rounds ? [`${t.rounds} round${t.rounds === 1 ? '' : 's'}`, t.state === 'done' ? 'good' : 'muted'] : ['Not started', 'muted'] },
        { key: 'review', name: 'Code review', v: out('review', t.review) },
        { key: 'test', name: 'Tests', v: out('test', t.test) },
        { key: 'security', name: 'Security', v: t.security ? out('security', t.security_result) : ['Not needed', 'muted'] },
    ];
}

// Story text and notes load when you open a story.
const files = ref({});
async function readFile(path) {
    if (files.value[path] !== undefined) return;
    files.value = { ...files.value, [path]: null };
    const res = await api.get(`/projects/${id.value}/memory/file?path=${encodeURIComponent(path)}`).catch(() => ({ content: 'Could not load this file.' }));
    files.value = { ...files.value, [path]: res.content.replace(/^---[\s\S]*?---\s*/, '') };
}
watch(story, (t) => t?.file && readFile(t.file), { immediate: true });
const shownNote = ref({});
function showNote(t, path) {
    shownNote.value = { ...shownNote.value, [t.n]: shownNote.value[t.n] === path ? null : path };
    if (shownNote.value[t.n]) readFile(path);
}
watch(storyN, async (n, before) => {
    if (n || before) {
        await nextTick();
        document.getElementById('tickets')?.scrollIntoView({ block: 'start' });
    }
});

// Refresh when a run of this project starts or finishes (the store follows the current project live).
let timer = null;
watch(
    () => (store.projectId === id.value ? store.activity.map((r) => `${r.id}:${r.status}`).slice(0, 5).join() : ''),
    (now, before) => {
        if (!before || now === before) return;
        clearTimeout(timer);
        timer = setTimeout(load, 1500);
    },
);
onBeforeUnmount(() => clearTimeout(timer));

// ---------- formatting ----------
const compact = (n) => {
    n = n ?? 0;
    if (n >= 1e6) return `${(n / 1e6).toFixed(n >= 1e7 ? 0 : 1)}M`;
    if (n >= 1e3) return `${(n / 1e3).toFixed(n >= 1e4 ? 0 : 1)}k`;
    return String(n);
};
const hours = (s) => {
    if (!s) return '0m';
    const h = Math.floor(s / 3600);
    const m = Math.round((s % 3600) / 60);
    return h ? `${h}h ${m}m` : `${m}m`;
};
const dayLabel = (d, long = false) =>
    new Date(`${d}T12:00:00Z`).toLocaleDateString([], long ? { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' } : { month: 'short', day: 'numeric', timeZone: 'UTC' });
const typeLabel = (t) => TYPES[t]?.name ?? t.replace('_', ' ');
const STATUS = {
    completed: ['Done', 'var(--green)'],
    failed: ['Failed', 'var(--red)'],
    stopped: ['Stopped', 'var(--muted)'],
    rejected: ['Rejected', 'var(--muted)'],
    running: ['Running', 'var(--info)'],
    queued: ['Queued', 'var(--info)'],
    paused: ['Paused', 'var(--amber)'],
    needs_approval: ['Needs you', 'var(--amber)'],
    waiting: ['Waiting', 'var(--muted)'],
};
const STEP_NAMES = { review: 'Code review', test: 'Tests', security: 'Security', verify: 'Verify' };

// ---------- the request in flight, live from the store (any type: adjustments have no stories) ----------
const live = computed(() => {
    const r = store.currentRequest;
    return r && r.project_id === id.value && ['queued', 'running', 'needs_approval', 'paused', 'waiting'].includes(r.status) ? r : null;
});
const liveRun = computed(() => (live.value?.runs ?? []).filter((x) => x.status === 'running').at(-1) ?? null);
const liveStep = computed(() => {
    const step = liveRun.value?.step ?? live.value?.current_step;
    return step ? (STEP_NAMES[step] ?? STEP_LABELS[step] ?? step) : null;
});

// ---------- the tickets' request: stages, counted as on the Live activity page ----------
const runReq = ref(null);
const workflowDefs = ref(null);
async function loadRun() {
    const rid = tickets.value.request?.id;
    if (!rid) {
        runReq.value = null;
        return;
    }
    if (!workflowDefs.value) {
        const list = await api.get('/workflows').catch(() => []);
        workflowDefs.value = Object.fromEntries(list.map((w) => [w.key, w]));
    }
    runReq.value = await api.get(`/requests/${rid}`).catch(() => null);
}
watch(() => data.value, loadRun);
const runTiles = computed(() => {
    const r = runReq.value;
    if (!r) return [];
    const def = workflowDefs.value?.[r.workflow ?? r.type];
    return [
        { label: 'Stages done', value: def ? stagesDoneText(stageList(def, r)) : '—', sub: `request #${r.id}` },
    ];
});

// ---------- counters ----------
const tiles = computed(() => {
    const c = data.value?.counters;
    if (!c) return [];
    const b = c.bugs;
    const bugParts = [b.review && `${b.review} review`, b.tests && `${b.tests} tests`, b.security && `${b.security} security`, b.verify && `${b.verify} verify`, b.bugfix_requests && `${b.bugfix_requests} bugfix req.`].filter(Boolean);
    return [
        { label: 'Bugs found', value: b.total, sub: bugParts.join(' · ') || 'no check sent work back', hint: 'Check rounds that sent work back (review or security CHANGES, tests FAIL) plus bugfix requests.' },
        { label: 'Tokens', value: compact(c.tokens.in + c.tokens.out), sub: `in ${compact(c.tokens.in)} · cached ${compact(c.tokens.cached)} · out ${compact(c.tokens.out)}${c.tokens.cost_usd ? ` · $${c.tokens.cost_usd.toFixed(2)}` : ''}` },
        { label: 'Agent time', value: hours(c.agent_seconds), sub: `${c.approvals.total} approvals · ${c.approvals.pending} pending` },
    ];
});

// ---------- runs per day (stacked: other runs + sent back) ----------
const daily = computed(() => data.value?.daily ?? []);
const dailyMax = computed(() => {
    const m = Math.max(1, ...daily.value.map((d) => d.runs));
    const step = m <= 4 ? 1 : m <= 10 ? 2 : m <= 25 ? 5 : m <= 50 ? 10 : 20;
    return Math.ceil(m / step) * step;
});
const xLabels = computed(() => {
    const n = daily.value.length;
    if (!n) return [];
    const idx = n <= 8 ? [...Array(n).keys()] : [0, Math.floor(n / 3), Math.floor((2 * n) / 3), n - 1];
    return idx.map((i) => ({ i, left: `${((i + 0.5) / n) * 100}%`, text: dayLabel(daily.value[i].date) }));
});

// ---------- shared tooltip ----------
const tip = ref(null);
function showTip(e, title, lines) {
    const r = e.currentTarget.getBoundingClientRect();
    tip.value = { x: r.left + r.width / 2, y: r.top, title, lines };
}
const hideTip = () => (tip.value = null);

// ---------- check outcomes ----------
const OUTCOMES = [
    { key: 'passed', label: 'Passed', cls: 'st-good' },
    { key: 'sent_back', label: 'Sent back', cls: 'st-serious' },
    { key: 'failed', label: 'Failed', cls: 'st-critical' },
    { key: 'stopped', label: 'Stopped', cls: 'st-muted' },
];
const checks = computed(() =>
    (data.value?.checks ?? []).map((c) => {
        const total = OUTCOMES.reduce((s, o) => s + c[o.key], 0);
        return { ...c, total, parts: OUTCOMES.filter((o) => c[o.key] > 0).map((o) => ({ ...o, n: c[o.key], pct: (c[o.key] / total) * 100 })) };
    }),
);
const usedOutcomes = computed(() => OUTCOMES.filter((o) => checks.value.some((c) => c[o.key] > 0)));

// ---------- ranked bars ----------
const agents = computed(() => {
    const list = data.value?.by_agent ?? [];
    const max = Math.max(1, ...list.map((a) => a.runs));
    return list.map((a) => ({ ...a, pct: (a.runs / max) * 100 }));
});
const types = computed(() => {
    const list = data.value?.by_type ?? [];
    const max = Math.max(1, ...list.map((t) => t.count));
    return list.map((t) => ({ ...t, pct: (t.count / max) * 100 }));
});
const engines = computed(() => data.value?.by_engine ?? []);
const docs = computed(() => data.value?.documents ?? []);
const rangeText = computed(() => (days.value ? `last ${days.value} days` : 'all time'));
</script>

<template>
    <main class="pdash" style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 20px">
        <PageHeader :title="data?.project?.name ?? 'Project dashboard'" :sub="data?.project?.path ?? ''"  no-back>
            <template #actions>
                <button class="btn" type="button" @click="go('/activity')">Live activity</button>
                <button class="btn" type="button" @click="go('/memory')">Memory</button>
                <button class="btn btn-p" type="button" @click="go('/')">New request</button>
                <button class="btn btn-remove" type="button" :aria-expanded="removing" @click="removing = !removing; removeError = ''">Remove project</button>
            </template>
        </PageHeader>

        <div v-if="removing" class="remove-box" role="group" aria-label="Remove project">
            <div style="font-weight: 600">Remove {{ data?.project?.name ?? 'this project' }} from Ghost?</div>
            <div style="font-size: 13px; color: var(--muted); line-height: 1.5">
                Ghost forgets its requests, run history, approvals, lessons and the templates saved for this project only. This cannot be undone.
                The folder and its <span class="mono">.aiw/</span> memory stay on disk untouched; onboard the folder again to bring it back.
            </div>
            <p v-if="removeError" role="alert" style="margin: 0; font-size: 13px; color: var(--red)">{{ removeError }}</p>
            <div style="display: flex; gap: 8px; flex-wrap: wrap">
                <button class="btn btn-danger" type="button" :disabled="removeBusy" @click="confirmRemove">{{ removeBusy ? 'Removing…' : 'Remove from Ghost' }}</button>
                <button class="btn" type="button" :disabled="removeBusy" @click="removing = false">Cancel</button>
            </div>
        </div>

        <!-- One row above the content: Back on the left, filters on the right -->
        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px">
            <BackLink :fallback="storyN ? { to: backTo, label: 'all tickets' } : { to: '/projects', label: 'Projects' }" />
            <span style="flex-grow: 1" />
            <div role="group" aria-label="Time range" class="seg">
                <button v-for="r in RANGES" :key="r.label" type="button" :aria-pressed="days === r.days" :class="{ on: days === r.days }" @click="setRange(r.days)">{{ r.label }}</button>
            </div>
        </div>

        <p v-if="error" role="alert" style="margin: 0; color: var(--red)">{{ error }}</p>
        <p v-else-if="!data && loading" style="margin: 0; color: var(--muted)">Loading…</p>

        <template v-if="data">
            <!-- Story focus: one story, drilled down from the list or the board -->
            <section v-if="storyN" id="tickets" class="focus" aria-label="Story" style="scroll-margin-top: 16px">
                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px">
                    <span style="font-size: 13px; color: var(--muted)">Request #{{ tickets.request?.id }} · story {{ storyN }} of {{ tickets.stories.length }}</span>
                    <span style="flex-grow: 1" />
                    <RouterLink v-if="prevStory" :to="storyTo(prevStory.n)" class="btn" style="min-height: 36px" :aria-label="`Previous: story ${prevStory.n}`">← #{{ prevStory.n }}</RouterLink>
                    <RouterLink v-if="nextStory" :to="storyTo(nextStory.n)" class="btn" style="min-height: 36px" :aria-label="`Next: story ${nextStory.n}`">#{{ nextStory.n }} →</RouterLink>
                </div>

                <div class="focus-grid">
                    <nav class="card" aria-label="Stories" style="padding: 10px; display: flex; flex-direction: column; gap: 2px; align-self: start">
                        <RouterLink v-for="t in tickets.stories" :key="t.n" :to="storyTo(t.n)" class="frow" :class="{ on: t.n === storyN }" :aria-current="t.n === storyN ? 'true' : undefined">
                            <span class="dot" :style="{ background: TICKET[t.state][1] }" />
                            <span class="tnum">#{{ t.n }}</span>
                            <span style="flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ t.title }}</span>
                            <span v-if="t.bugs" style="color: var(--amber); font-size: 12px; font-weight: 600">{{ t.bugs }}</span>
                        </RouterLink>
                    </nav>

                    <article v-if="story" class="card" style="padding: 20px 22px; display: flex; flex-direction: column; gap: 18px; min-width: 0">
                        <div>
                            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 12px; color: var(--muted)">
                                <span class="chip" :style="{ color: TICKET[story.state][1], borderColor: 'transparent', background: `color-mix(in srgb, ${TICKET[story.state][1]} 14%, transparent)`, fontWeight: 600 }">
                                    <span v-if="story.state === 'in_progress'" class="spin" aria-hidden="true" /><span v-else class="dot" :style="{ background: TICKET[story.state][1] }" />{{ TICKET[story.state][0] }}
                                </span>
                                <span v-if="story.agent">{{ story.agent }}</span>
                                <span v-if="story.parts.length > 1">· PRD stories {{ story.parts.join(', ') }}</span>
                                <span v-if="story.security">· security-sensitive</span>
                            </div>
                            <h2 style="margin: 8px 0 0; font-size: 20px; line-height: 1.3">{{ story.title }}</h2>
                        </div>

                        <p v-if="tickets.request?.hold && ['paused', 'in_progress', 'waiting'].includes(story.state)" class="hold">{{ tickets.request.hold }}</p>

                        <div class="steps" aria-label="Checks">
                            <div v-for="p in stepsOf(story)" :key="p.key" class="stepbox" :class="p.v[1]">
                                <div class="lbl">{{ p.name }}</div>
                                <div style="font-weight: 600; margin-top: 4px">{{ p.v[0] }}</div>
                            </div>
                        </div>

                        <div class="steps">
                            <div class="statbox"><div class="lbl">Build rounds</div><div class="statv">{{ story.rounds }}</div></div>
                            <div class="statbox"><div class="lbl">Bugs found</div><div class="statv" :style="{ color: story.bugs ? 'var(--amber)' : undefined }">{{ story.bugs }}</div></div>
                            <div class="statbox"><div class="lbl">Tokens</div><div class="statv">{{ compact(story.tokens) }}</div></div>
                            <div class="statbox"><div class="lbl">Agent time</div><div class="statv">{{ hours(story.seconds) }}</div></div>
                        </div>

                        <div v-if="story.findings.length" style="display: flex; flex-direction: column; gap: 8px">
                            <h3 class="h3">Bugs found on this story</h3>
                            <div v-for="(f, i) in story.findings" :key="i" class="bug">
                                <div style="color: var(--muted); font-size: 12px">{{ STEP_NAMES[f.step] ?? f.step }} · {{ f.verdict === 'tests_fail' ? 'tests failed' : 'changes asked' }} · {{ f.agent }} · {{ ago(f.at) }}</div>
                                <ul style="margin: 4px 0 0; padding-left: 18px; display: flex; flex-direction: column; gap: 3px; font-size: 13px">
                                    <li v-for="(x, j) in f.findings" :key="j">{{ x }}</li>
                                </ul>
                            </div>
                        </div>

                        <div>
                            <h3 class="h3">Story</h3>
                            <pre class="mdtext">{{ story.file ? (files[story.file] ?? 'Loading…') : 'No story file.' }}</pre>
                        </div>

                        <div v-if="story.notes.length" style="display: flex; flex-direction: column; gap: 8px">
                            <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center">
                                <h3 class="h3" style="margin-right: 6px">Notes</h3>
                                <button v-for="nt in story.notes" :key="nt.path" type="button" class="btn" style="min-height: 32px; font-size: 12px; padding: 0 10px" :aria-pressed="shownNote[story.n] === nt.path" @click="showNote(story, nt.path)">{{ nt.label }}</button>
                            </div>
                            <pre v-if="shownNote[story.n]" class="mdtext">{{ files[shownNote[story.n]] ?? 'Loading…' }}</pre>
                        </div>

                        <div style="font-size: 12px; color: var(--muted)"><template v-if="story.started_at">Started {{ ago(story.started_at) }}</template><template v-if="story.finished_at"> · done {{ ago(story.finished_at) }}</template></div>
                    </article>
                    <p v-else class="card" style="margin: 0; padding: 20px; color: var(--muted)">This request has no story {{ storyN }}.</p>
                </div>
            </section>

            <template v-else>
                <!-- In progress: the request being worked on now, whatever its type -->
                <section v-if="live" class="card live" aria-label="In progress" aria-live="polite">
                    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 10px">
                        <span class="chip" :style="{ color: STATUS[live.status][1], borderColor: 'transparent', background: `color-mix(in srgb, ${STATUS[live.status][1]} 14%, transparent)`, fontWeight: 600 }">
                            <span v-if="live.status === 'running'" class="spin" aria-hidden="true" /><span v-else class="dot" :style="{ background: STATUS[live.status][1] }" />{{ STATUS[live.status][0] }}
                        </span>
                        <span style="font-weight: 600; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex: 1">#{{ live.id }} · {{ live.title }}</span>
                        <button class="btn" type="button" @click="go('/activity')">Open</button>
                    </div>
                    <div style="font-size: 13px; color: var(--muted)">
                        {{ live.type_label ?? typeLabel(live.type) }}<template v-if="liveStep"> · {{ liveStep }}</template><template v-if="liveRun"> · {{ liveRun.agent_name ?? 'agent' }} on {{ ENGINE_LABELS[liveRun.engine] ?? liveRun.engine }}<template v-if="liveRun.model"> {{ liveRun.model }}</template></template>
                        <template v-if="tickets.request && tickets.request.id !== live.id"> · you picked the tickets of #{{ tickets.request.id }} below</template>
                    </div>
                    <p v-if="live.status === 'paused' && live.hold?.text" class="hold" style="margin: 0">{{ live.hold.text }}</p>
                </section>

                <!-- Counters -->
                <section aria-label="Counters" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px">
                    <div v-for="t in [...runTiles, ...tiles]" :key="t.label" class="card" style="padding: 14px 16px" :title="t.hint">
                        <div class="lbl">{{ t.label }}</div>
                        <div :class="{ mono: t.mono }" style="font-size: 26px; font-weight: 700; margin-top: 6px; font-variant-numeric: tabular-nums">{{ t.value }}</div>
                        <div style="font-size: 12px; color: var(--muted); margin-top: 2px">{{ t.sub }}</div>
                    </div>
                </section>

                <!-- Tickets: the stories of the running (or chosen) request, as a list or a board -->
                <section id="tickets" class="card" style="padding: 18px 20px; scroll-margin-top: 16px; min-width: 0" aria-labelledby="tickets-h">
                    <div style="display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 12px">
                        <div style="min-width: 0">
                            <h2 id="tickets-h" class="h2">Tickets</h2>
                            <div v-if="tickets.request" style="font-size: 12px; color: var(--muted); margin-top: 2px">
                                {{ tickets.stories.length ? 'Stories of request' : 'Request' }} #{{ tickets.request.id }} · {{ (STATUS[tickets.request.status] ?? [tickets.request.status])[0] }}<template v-if="tickets.counts?.bugs"> · {{ tickets.counts.bugs }} bug{{ tickets.counts.bugs === 1 ? '' : 's' }} found</template>
                            </div>
                            <div v-else style="font-size: 12px; color: var(--muted); margin-top: 2px">No request with stories yet. New project and Feature requests split their work into stories.</div>
                        </div>
                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap">
                            <template v-if="tickets.choices.length">
                                <label for="ticket-req" class="lbl">Request</label>
                                <select id="ticket-req" class="sel" :value="tickets.request?.id ?? ''" @change="pickRequest">
                                    <option v-for="c in tickets.choices" :key="c.id" :value="c.id">#{{ c.id }} · {{ c.title.length > 48 ? `${c.title.slice(0, 48)}…` : c.title }}{{ c.tickets ? '' : ' (no tickets)' }}</option>
                                </select>
                            </template>
                            <div v-if="tickets.stories.length" role="group" aria-label="Ticket view" class="seg">
                                <button type="button" :aria-pressed="view === 'list'" :class="{ on: view === 'list' }" @click="setView('list')">List</button>
                                <button type="button" :aria-pressed="view === 'board'" :class="{ on: view === 'board' }" @click="setView('board')">Board</button>
                            </div>
                        </div>
                    </div>

                    <div v-if="tickets.request && !tickets.stories.length" style="margin-top: 14px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 16px; border-radius: 10px; background: var(--panel2)">
                        <div style="min-width: 0; flex: 1 1 320px">
                            <div style="font-weight: 600">Request #{{ tickets.request.id }} has no tickets{{ splits ? ' yet' : '' }}</div>
                            <div style="font-size: 13px; color: var(--muted); margin-top: 2px">Ghost makes tickets only when a New project or Feature request runs its planning step. Follow this request in Live activity.</div>
                        </div>
                        <div style="display: flex; gap: 8px; flex-wrap: wrap">
                            <button class="btn" type="button" @click="go(`/activity?request=${tickets.request.id}`)">Live activity</button>
                            <RouterLink v-if="lastWithTickets" class="btn" :to="{ query: { ...route.query, request: lastWithTickets.id }, hash: '#tickets' }">Show tickets of #{{ lastWithTickets.id }}</RouterLink>
                        </div>
                    </div>

                    <template v-if="tickets.request && tickets.stories.length">
                        <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 14px; margin-top: 14px">
                            <div style="font-size: 22px; font-weight: 700; font-variant-numeric: tabular-nums">{{ tickets.counts.done }} / {{ tickets.counts.total }}</div>
                            <div class="meter" style="flex: 1 1 240px" role="img" :aria-label="`${tickets.counts.done} of ${tickets.counts.total} tickets done`">
                                <div v-for="p in ticketBar" :key="p.key" class="meter-part" :class="p.cls" :style="{ width: `${p.pct}%` }" :title="`${p.label}: ${p.n}`" />
                            </div>
                            <div style="display: flex; gap: 12px; font-size: 12px; color: var(--muted)">
                                <span v-for="p in ticketBar" :key="p.key" class="key"><span class="sw" :class="p.cls" />{{ p.label }} {{ p.n }}</span>
                            </div>
                        </div>

                        <!-- List -->
                        <template v-if="view === 'list'">
                            <div role="group" aria-label="Filter tickets" class="seg" style="margin-top: 14px">
                                <button v-for="[k, label] in TICKET_FILTERS" :key="k" type="button" :aria-pressed="ticketFilter === k" :class="{ on: ticketFilter === k }" @click="ticketFilter = k">{{ label }}</button>
                            </div>
                            <p v-if="!shownTickets.length" style="margin: 12px 0 0; color: var(--muted); font-size: 13px">No tickets here.</p>
                            <div v-else class="tlist" style="margin-top: 12px">
                                <div class="trow thead" aria-hidden="true"><span>#</span><span>Story</span><span>State</span><span>Rounds</span><span>Bugs</span></div>
                                <RouterLink v-for="t in shownTickets" :key="t.n" :to="storyTo(t.n)" class="trow" :class="{ current: ['in_progress', 'waiting', 'paused'].includes(t.state) }">
                                    <span class="tnum">#{{ t.n }}</span>
                                    <span style="min-width: 0">
                                        <span style="display: block; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ t.title }}</span>
                                        <span style="display: block; font-size: 12px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap">
                                            <template v-if="t.step">{{ STEP_LABELS[t.step] ?? t.step }} · </template>{{ t.agent ?? 'Not started' }}<template v-if="t.parts.length > 1"> · PRD {{ t.parts.join(', ') }}</template>
                                        </span>
                                    </span>
                                    <span class="chip" :style="{ justifySelf: 'start', color: TICKET[t.state][1], borderColor: 'transparent', background: `color-mix(in srgb, ${TICKET[t.state][1]} 14%, transparent)`, fontWeight: 600 }">
                                        <span v-if="t.state === 'in_progress'" class="spin" aria-hidden="true" /><span v-else class="dot" :style="{ background: TICKET[t.state][1] }" />{{ TICKET[t.state][0] }}
                                    </span>
                                    <span class="num">{{ t.rounds }}</span>
                                    <span class="num" :style="{ color: t.bugs ? 'var(--amber)' : 'var(--muted)', fontWeight: t.bugs ? 600 : 400 }">{{ t.bugs }}</span>
                                </RouterLink>
                            </div>
                        </template>

                        <!-- Board -->
                        <div v-else class="kanban" style="margin-top: 14px">
                            <div v-for="c in columns" :key="c.key" class="kcol" :aria-label="`${c.label}: ${c.items.length}`" role="group">
                                <div style="display: flex; justify-content: space-between; align-items: center; padding: 2px 4px">
                                    <span class="lbl" :style="{ color: c.color }">{{ c.label }}</span>
                                    <span style="font-size: 12px; color: var(--muted); font-variant-numeric: tabular-nums">{{ c.items.length }}</span>
                                </div>
                                <div v-if="!c.items.length" class="kempty">{{ c.empty }}</div>
                                <RouterLink v-for="t in c.items" :key="t.n" :to="storyTo(t.n)" class="kcard" :class="{ hot: c.key === 'attention' }">
                                    <div style="display: flex; justify-content: space-between; gap: 8px; font-size: 12px; color: var(--muted)">
                                        <span class="tnum">#{{ t.n }}</span>
                                        <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ t.step ? (STEP_LABELS[t.step] ?? t.step) : (t.agent ?? '') }}</span>
                                    </div>
                                    <div style="font-size: 13px; font-weight: 600; line-height: 1.4; color: var(--text)">{{ t.title }}</div>
                                    <div style="display: flex; flex-wrap: wrap; gap: 6px">
                                        <span v-if="t.state === 'in_progress'" class="chip" style="color: var(--info)"><span class="spin" aria-hidden="true" />Working</span>
                                        <span v-else-if="c.key === 'attention'" class="chip" :style="{ color: TICKET[t.state][1] }">{{ TICKET[t.state][0] }}</span>
                                        <span v-if="t.rounds > 1" class="chip">{{ t.rounds }} rounds</span>
                                        <span v-if="t.bugs" class="chip" style="color: var(--amber)">{{ t.bugs }} bug{{ t.bugs === 1 ? '' : 's' }}</span>
                                        <span v-if="t.review === 'changes'" class="chip" style="color: var(--red)">Review: changes</span>
                                        <span v-if="t.test === 'tests_fail'" class="chip" style="color: var(--red)">Tests failed</span>
                                        <span v-if="t.security" class="chip">Security</span>
                                    </div>
                                </RouterLink>
                            </div>
                        </div>
                    </template>
                </section>

                <div class="row-main">
                    <!-- Runs per day -->
                    <section class="card" style="padding: 18px 20px" aria-labelledby="runs-day">
                        <div style="display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 10px">
                            <div>
                                <h2 id="runs-day" class="h2">Runs per day</h2>
                                <div style="font-size: 12px; color: var(--muted)">{{ rangeText }} · days in {{ TZ }}</div>
                            </div>
                            <div style="display: flex; align-items: center; gap: 14px; font-size: 12px; color: var(--muted)">
                                <span class="key"><span class="sw s1" />Runs</span>
                                <span class="key"><span class="sw s2" />Sent back (bug found)</span>
                                <button type="button" class="linkbtn" :aria-pressed="showTable" @click="showTable = !showTable">{{ showTable ? 'Show chart' : 'Show table' }}</button>
                            </div>
                        </div>

                        <div v-if="!showTable" style="display: grid; grid-template-columns: auto 1fr; gap: 0 8px; margin-top: 14px">
                            <div style="display: flex; flex-direction: column; justify-content: space-between; height: 180px; font-size: 11px; color: var(--muted); text-align: right; font-variant-numeric: tabular-nums">
                                <span>{{ dailyMax }}</span><span>{{ dailyMax / 2 }}</span><span>0</span>
                            </div>
                            <div style="position: relative; height: 180px" @mouseleave="hideTip">
                                <div class="grid" style="top: 0" /><div class="grid" style="top: 50%" /><div class="grid base" style="bottom: 0" />
                                <div style="position: absolute; inset: 0; display: flex; align-items: stretch">
                                    <div
                                        v-for="d in daily"
                                        :key="d.date"
                                        class="col"
                                        tabindex="0"
                                        :aria-label="`${dayLabel(d.date, true)}: ${d.runs} runs, ${d.sent_back} sent back`"
                                        @mouseenter="showTip($event, dayLabel(d.date, true), [`${d.runs} runs`, `${d.sent_back} sent back`, `${d.failed} failed`, `${compact(d.tokens)} tokens`])"
                                        @focus="showTip($event, dayLabel(d.date, true), [`${d.runs} runs`, `${d.sent_back} sent back`, `${d.failed} failed`, `${compact(d.tokens)} tokens`])"
                                        @blur="hideTip"
                                    >
                                        <div class="stack" :style="{ height: `${(d.runs / dailyMax) * 100}%` }">
                                            <div v-if="d.runs - d.sent_back > 0" class="seg-bar s1" :style="{ flexGrow: d.runs - d.sent_back }" />
                                            <div v-if="d.sent_back > 0" class="seg-bar s2" :style="{ flexGrow: d.sent_back }" />
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div />
                            <div style="position: relative; height: 18px; font-size: 11px; color: var(--muted)">
                                <span v-for="l in xLabels" :key="l.i" :style="{ position: 'absolute', left: l.left, transform: 'translateX(-50%)', top: '4px', whiteSpace: 'nowrap' }">{{ l.text }}</span>
                            </div>
                        </div>

                        <div v-else style="max-height: 260px; overflow: auto; margin-top: 12px">
                            <table class="tbl">
                                <thead><tr><th>Day</th><th>Runs</th><th>Sent back</th><th>Failed</th><th>Tokens</th></tr></thead>
                                <tbody>
                                    <tr v-for="d in [...daily].reverse()" :key="d.date">
                                        <td>{{ dayLabel(d.date, true) }}</td><td>{{ d.runs }}</td><td>{{ d.sent_back }}</td><td>{{ d.failed }}</td><td>{{ compact(d.tokens) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <!-- Check outcomes -->
                    <section class="card" style="padding: 18px 20px" aria-labelledby="checks-h">
                        <h2 id="checks-h" class="h2">Check rounds</h2>
                        <div style="font-size: 12px; color: var(--muted)">How review, tests and security came out · {{ rangeText }}</div>
                        <p v-if="!checks.length" style="margin: 14px 0 0; color: var(--muted); font-size: 13px">No check rounds yet.</p>
                        <template v-else>
                            <div style="display: flex; flex-wrap: wrap; gap: 12px; margin-top: 12px; font-size: 12px; color: var(--muted)">
                                <span v-for="o in usedOutcomes" :key="o.key" class="key"><span class="sw" :class="o.cls" />{{ o.label }}</span>
                            </div>
                            <div v-for="c in checks" :key="c.step" style="margin-top: 14px">
                                <div style="display: flex; justify-content: space-between; font-size: 13px">
                                    <span style="font-weight: 600">{{ c.label }}</span>
                                    <span style="color: var(--muted)">{{ c.total }} rounds · {{ c.sent_back }} sent back</span>
                                </div>
                                <div class="meter" style="margin-top: 6px">
                                    <div
                                        v-for="p in c.parts"
                                        :key="p.key"
                                        class="meter-part"
                                        :class="p.cls"
                                        :style="{ width: `${p.pct}%` }"
                                        tabindex="0"
                                        :aria-label="`${c.label}: ${p.n} ${p.label.toLowerCase()}`"
                                        @mouseenter="showTip($event, c.label, [`${p.label}: ${p.n} of ${c.total}`, `${Math.round(p.pct)}%`])"
                                        @mouseleave="hideTip"
                                        @focus="showTip($event, c.label, [`${p.label}: ${p.n} of ${c.total}`, `${Math.round(p.pct)}%`])"
                                        @blur="hideTip"
                                    />
                                </div>
                            </div>
                        </template>
                    </section>
                </div>

                <div class="row-3">
                    <!-- Work by agent -->
                    <section class="card" style="padding: 18px 20px" aria-labelledby="agents-h">
                        <h2 id="agents-h" class="h2">Runs by agent</h2>
                        <div style="font-size: 12px; color: var(--muted)">{{ rangeText }}</div>
                        <p v-if="!agents.length" style="margin: 14px 0 0; color: var(--muted); font-size: 13px">No runs yet.</p>
                        <div
                            v-for="a in agents"
                            :key="a.name"
                            class="rank"
                            tabindex="0"
                            @mouseenter="showTip($event, a.name, [`${a.runs} runs · ${a.failed} failed`, `${compact(a.tokens)} tokens`, `${hours(a.seconds)} working`])"
                            @mouseleave="hideTip"
                            @focus="showTip($event, a.name, [`${a.runs} runs · ${a.failed} failed`, `${compact(a.tokens)} tokens`, `${hours(a.seconds)} working`])"
                            @blur="hideTip"
                        >
                            <span class="rank-name">{{ a.name }}</span>
                            <div class="rank-track"><div class="rank-bar s1" :style="{ width: `${a.pct}%` }" /></div>
                            <span class="rank-val">{{ a.runs }}</span>
                        </div>
                    </section>

                    <!-- Engines -->
                    <section class="card" style="padding: 18px 20px" aria-labelledby="engines-h">
                        <h2 id="engines-h" class="h2">Engines</h2>
                        <div style="font-size: 12px; color: var(--muted)">{{ rangeText }}</div>
                        <p v-if="!engines.length" style="margin: 14px 0 0; color: var(--muted); font-size: 13px">No runs yet.</p>
                        <table v-else class="tbl" style="margin-top: 10px">
                            <thead><tr><th>Engine</th><th>Runs</th><th>Tokens</th><th>API cost</th></tr></thead>
                            <tbody>
                                <tr v-for="e in engines" :key="e.engine">
                                    <td style="font-weight: 600">{{ ENGINE_LABELS[e.engine] ?? e.engine }}</td>
                                    <td>{{ e.runs }}</td>
                                    <td>{{ compact(e.tokens) }}</td>
                                    <td>{{ e.cost_usd ? `$${e.cost_usd.toFixed(2)}` : '—' }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <div style="font-size: 12px; color: var(--muted); margin-top: 8px">CLI logins (Claude, Codex) are not billed here.</div>
                    </section>

                    <!-- Documents -->
                    <section class="card" style="padding: 18px 20px" aria-labelledby="docs-h">
                        <div style="display: flex; justify-content: space-between; align-items: baseline; gap: 10px">
                            <div>
                                <h2 id="docs-h" class="h2">Documents</h2>
                                <div style="font-size: 12px; color: var(--muted)">Everything in .aiw/ · all time</div>
                            </div>
                            <button type="button" class="linkbtn" @click="go('/memory')">Open memory →</button>
                        </div>
                        <p v-if="!docs.length" style="margin: 14px 0 0; color: var(--muted); font-size: 13px">No .aiw/ documents yet.</p>
                        <details v-for="g in docs" :key="g.group" class="docgrp">
                            <summary>
                                <span style="font-weight: 600">{{ g.label }}</span>
                                <span style="color: var(--muted); font-variant-numeric: tabular-nums">{{ g.count }}</span>
                            </summary>
                            <ul style="list-style: none; margin: 6px 0 4px; padding: 0; display: flex; flex-direction: column; gap: 4px">
                                <li v-for="f in g.latest" :key="f.path" style="display: flex; justify-content: space-between; gap: 10px; font-size: 12px">
                                    <span class="mono" style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap" :title="f.path">{{ f.name }}</span>
                                    <span style="color: var(--muted); white-space: nowrap">{{ ago(f.updated_at) }}</span>
                                </li>
                                <li v-if="g.count > g.latest.length" style="font-size: 12px; color: var(--muted)">+ {{ g.count - g.latest.length }} more</li>
                            </ul>
                        </details>
                    </section>
                </div>

                <!-- Recent requests -->
                <section class="card" style="padding: 18px 20px" aria-labelledby="req-h">
                    <div style="display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 10px">
                        <h2 id="req-h" class="h2">Recent requests</h2>
                        <div v-if="types.length" style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center" aria-label="Requests by type">
                            <span style="font-size: 12px; color: var(--muted)">{{ rangeText }}:</span>
                            <span v-for="t in types" :key="t.type" class="chip">{{ t.label }} <b style="color: var(--text)">{{ t.count }}</b></span>
                        </div>
                    </div>
                    <p v-if="!data.recent_requests.length" style="margin: 14px 0 0; color: var(--muted); font-size: 13px">No requests in this range.</p>
                    <div v-else style="overflow-x: auto; margin-top: 10px">
                        <table class="tbl">
                            <thead><tr><th>Request</th><th>Status</th><th>Runs</th><th>When</th></tr></thead>
                            <tbody>
                                <tr v-for="r in data.recent_requests" :key="r.id">
                                    <td style="max-width: 520px">
                                        <div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap" :title="r.title">#{{ r.id }} {{ r.title }}</div>
                                        <div style="font-size: 11px; color: var(--muted)">{{ typeLabel(r.type) }} · {{ compact(r.tokens) }} tokens</div>
                                    </td>
                                    <td><span class="key" style="font-size: 12px"><span class="dot" :style="{ background: (STATUS[r.status] ?? [r.status, 'var(--muted)'])[1] }" />{{ (STATUS[r.status] ?? [r.status])[0] }}</span></td>
                                    <td>{{ r.runs }}</td>
                                    <td style="color: var(--muted); white-space: nowrap">{{ ago(r.created_at) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </template>
        </template>

        <div v-if="tip" class="tip" role="tooltip" :style="{ left: `${tip.x}px`, top: `${tip.y}px` }">
            <div style="font-weight: 600; margin-bottom: 2px">{{ tip.title }}</div>
            <div v-for="l in tip.lines" :key="l">{{ l }}</div>
        </div>
    </main>
</template>

<style>
/* Chart colours: categorical slots 1-2 and the fixed status steps, selected per theme. */
.aiw-light .pdash { --s1: #257de0; --s2: #f47230; }
.aiw-dark .pdash { --s1: #338ced; --s2: #e76624; }
.pdash { --st-good: #0aac23; --st-serious: #f18a59; --st-critical: #dc3c3d; }
</style>

<style scoped>
.h2 { margin: 0; font-size: 15px; font-weight: 600; }
.seg { display: inline-flex; border: 1px solid var(--border); border-radius: 8px; overflow: hidden; background: var(--panel2); }
.seg button { font: inherit; font-size: 13px; padding: 0 12px; min-height: 36px; border: 0; background: transparent; color: var(--muted); cursor: pointer; }
.seg button + button { border-left: 1px solid var(--border); }
.seg button.on { background: var(--panel); color: var(--text); font-weight: 600; }
.linkbtn { font: inherit; font-size: 12px; background: none; border: 0; color: var(--accent); cursor: pointer; padding: 4px 0; }
.key { display: inline-flex; align-items: center; gap: 6px; }
.sw { display: inline-block; width: 10px; height: 10px; border-radius: 3px; flex-shrink: 0; }
.s1 { background: var(--s1); }
.s2 { background: var(--s2); }
.st-good { background: var(--st-good); }
.st-serious { background: var(--st-serious); }
.st-critical { background: var(--st-critical); }
.st-muted { background: var(--muted); }
.st-info { background: var(--info); }
.sel { font: inherit; font-size: 13px; min-height: 36px; padding: 0 10px; border-radius: 8px; border: 1px solid var(--border); background: var(--panel2); color: var(--text); max-width: 340px; }
.tnum { font-variant-numeric: tabular-nums; color: var(--muted); font-weight: 600; min-width: 30px; }

.row-main { display: grid; grid-template-columns: minmax(0, 2fr) minmax(320px, 1fr); gap: 16px; }
.row-3 { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px; }
.row-main > .card, .row-3 > .card { min-width: 0; }
@media (max-width: 1100px) { .row-main { grid-template-columns: minmax(0, 1fr); } }

.remove-box { display: flex; flex-direction: column; gap: 10px; padding: 14px 16px; border-radius: 12px; border: 1px solid color-mix(in srgb, var(--red) 45%, var(--border)); background: color-mix(in srgb, var(--red) 6%, transparent); }
.btn-remove:hover, .btn-remove:focus-visible, .btn-remove[aria-expanded='true'] { background: var(--red); color: var(--bg); border-color: transparent; }
.btn-danger { background: var(--red); color: var(--bg); border-color: transparent; font-weight: 600; }
.btn-danger:disabled { opacity: 0.6; cursor: wait; }

.tlist { display: flex; flex-direction: column; }
.trow { display: grid; grid-template-columns: 44px minmax(0, 1fr) 140px 64px 48px; gap: 0 12px; align-items: center; padding: 10px 8px; border-top: 1px solid var(--border); font-size: 13px; color: var(--text); text-decoration: none; border-radius: 8px; }
.trow.thead { border-top: 0; padding-top: 0; font-size: 11px; font-weight: 600; letter-spacing: 0.05em; text-transform: uppercase; color: var(--muted); }
a.trow:hover, a.trow:focus-visible { background: var(--panel2); outline: none; }
a.trow:focus-visible { box-shadow: 0 0 0 2px var(--accent); }
.trow.current { background: color-mix(in srgb, var(--info) 6%, transparent); }
.num { font-variant-numeric: tabular-nums; }
@media (max-width: 640px) {
    .trow { grid-template-columns: 36px minmax(0, 1fr) auto; }
    .trow .num, .trow.thead span:nth-child(n + 4) { display: none; }
}

.kanban { display: grid; grid-template-columns: repeat(4, minmax(210px, 1fr)); gap: 12px; overflow-x: auto; padding-bottom: 4px; }
.kcol { background: var(--panel2); border: 1px solid var(--border); border-radius: 12px; padding: 10px; display: flex; flex-direction: column; gap: 8px; min-height: 160px; }
.kempty { border: 1px dashed var(--border); border-radius: 10px; padding: 16px; text-align: center; font-size: 12px; color: var(--muted); }
.kcard { display: flex; flex-direction: column; gap: 8px; padding: 12px; border-radius: 10px; border: 1px solid var(--border); background: var(--panel); text-decoration: none; }
.kcard:hover, .kcard:focus-visible { border-color: var(--accent); outline: none; }
.kcard.hot { border-color: color-mix(in srgb, var(--amber) 45%, var(--border)); }

/* Story focus */
.focus { display: flex; flex-direction: column; gap: 14px; }
.focus-grid { display: grid; grid-template-columns: 300px minmax(0, 1fr); gap: 16px; align-items: start; }
@media (max-width: 900px) { .focus-grid { grid-template-columns: minmax(0, 1fr); } }
.frow { display: flex; align-items: center; gap: 8px; padding: 8px 10px; border-radius: 8px; border: 1px solid transparent; font-size: 13px; color: var(--text); text-decoration: none; }
.frow:hover, .frow:focus-visible { background: var(--panel2); outline: none; }
.frow:focus-visible { box-shadow: 0 0 0 2px var(--accent); }
.frow.on { border-color: var(--accent); background: color-mix(in srgb, var(--accent) 12%, transparent); }
.h3 { margin: 0; font-size: 14px; font-weight: 600; }
.hold { margin: 0; white-space: pre-wrap; font-size: 13px; line-height: 1.5; padding: 12px 14px; border-radius: 10px; border: 1px solid color-mix(in srgb, var(--amber) 45%, var(--border)); background: color-mix(in srgb, var(--amber) 8%, transparent); }
.live { padding: 14px 18px; display: flex; flex-direction: column; gap: 8px; border-color: color-mix(in srgb, var(--info) 40%, var(--border)); }
.steps { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 10px; }
.stepbox { border-radius: 10px; padding: 12px 14px; border: 1px solid var(--border); background: var(--panel2); font-size: 13px; }
.stepbox.good { border-color: color-mix(in srgb, var(--green) 40%, var(--border)); background: color-mix(in srgb, var(--green) 8%, transparent); color: var(--green); }
.stepbox.bad { border-color: color-mix(in srgb, var(--red) 40%, var(--border)); background: color-mix(in srgb, var(--red) 8%, transparent); color: var(--red); }
.stepbox.now { border-color: color-mix(in srgb, var(--info) 45%, var(--border)); background: color-mix(in srgb, var(--info) 8%, transparent); color: var(--info); }
.stepbox.muted { color: var(--muted); }
.stepbox .lbl { color: var(--muted); }
.statbox { border-radius: 10px; padding: 12px 14px; background: var(--panel2); }
.statv { font-size: 20px; font-weight: 700; margin-top: 4px; font-variant-numeric: tabular-nums; }
.bug { border: 1px solid var(--border); border-radius: 10px; padding: 10px 12px; background: var(--panel2); }
.mdtext { margin: 4px 0 0; white-space: pre-wrap; word-break: break-word; font: inherit; font-size: 12.5px; line-height: 1.5; background: var(--panel2); border: 1px solid var(--border); border-radius: 8px; padding: 10px 12px; max-height: 320px; overflow: auto; }
.spin { width: 10px; height: 10px; border-radius: 50%; border: 2px solid color-mix(in srgb, currentColor 30%, transparent); border-top-color: currentColor; animation: tspin 0.8s linear infinite; }
@keyframes tspin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spin { animation: none; } }

.grid { position: absolute; left: 0; right: 0; height: 0; border-top: 1px dashed color-mix(in srgb, var(--border) 80%, transparent); }
.grid.base { border-top: 1px solid var(--border); }
.col { flex: 1 1 0; min-width: 0; display: flex; align-items: flex-end; justify-content: center; padding: 0 1px; outline: none; cursor: default; }
.col:hover, .col:focus-visible { background: color-mix(in srgb, var(--text) 5%, transparent); }
.stack { width: 100%; max-width: 22px; display: flex; flex-direction: column-reverse; gap: 2px; }
.seg-bar { min-height: 2px; }
.stack .seg-bar:last-child { border-radius: 4px 4px 0 0; }

.meter { display: flex; gap: 2px; height: 14px; }
.meter-part { min-width: 4px; outline: none; }
.meter-part:first-child { border-radius: 4px 0 0 4px; }
.meter-part:last-child { border-radius: 0 4px 4px 0; }
.meter-part:only-child { border-radius: 4px; }
.meter-part:focus-visible { box-shadow: 0 0 0 2px var(--text); }

.rank { display: grid; grid-template-columns: minmax(90px, 140px) 1fr 40px; align-items: center; gap: 10px; margin-top: 10px; font-size: 13px; outline: none; }
.rank:focus-visible { box-shadow: 0 0 0 2px var(--accent); border-radius: 6px; }
.rank-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.rank-track { height: 10px; }
.rank-bar { height: 100%; min-width: 2px; border-radius: 0 4px 4px 0; }
.rank-val { text-align: right; font-weight: 600; font-variant-numeric: tabular-nums; }

.tbl { width: 100%; border-collapse: collapse; font-size: 13px; }
.tbl th { text-align: left; font-size: 11px; font-weight: 600; color: var(--muted); text-transform: uppercase; letter-spacing: 0.04em; padding: 6px 8px; border-bottom: 1px solid var(--border); position: sticky; top: 0; background: var(--panel); }
.tbl td { padding: 7px 8px; border-bottom: 1px solid var(--border); font-variant-numeric: tabular-nums; }
.tbl tr:last-child td { border-bottom: 0; }

.docgrp { border-top: 1px solid var(--border); padding: 8px 0; }
.docgrp:first-of-type { margin-top: 10px; }
.docgrp summary { display: flex; justify-content: space-between; cursor: pointer; font-size: 13px; list-style: none; }
.docgrp summary::-webkit-details-marker { display: none; }

.tip { position: fixed; z-index: 50; transform: translate(-50%, calc(-100% - 8px)); pointer-events: none; background: var(--panel); color: var(--text); border: 1px solid var(--border); border-radius: 8px; padding: 6px 10px; font-size: 12px; box-shadow: 0 6px 20px rgb(0 0 0 / 0.18); white-space: nowrap; }
</style>
