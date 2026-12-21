<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import PageHeader from '../components/PageHeader.vue';
import StopButton from '../components/StopButton.vue';
import HandoffCard from '../components/HandoffCard.vue';
import ReviewFindingsList from '../components/ReviewFindingsList.vue';
import RunTokens from '../components/RunTokens.vue';
import { useDashboardStore } from '../stores/dashboard';
import { api } from '../lib/api';
import { ago, duration, tokens } from '../lib/format';

const store = useDashboardStore();
const router = useRouter();
const route = useRoute();

// Tabs live in the URL (/runs?tab=findings&project=3) so the Organization card can link here.
const tab = computed(() => (route.query.tab === 'findings' ? 'findings' : 'requests'));
const TABS = [
    ['requests', 'Requests'],
    ['findings', 'Review findings'],
];
function setTab(t) {
    router.replace({ query: { ...route.query, tab: t === 'requests' ? undefined : t } });
}
const findingsProject = computed({
    get: () => route.query.project ?? '',
    set: (v) => router.replace({ query: { ...route.query, project: v || undefined } }),
});
const rows = ref([]);
const meta = ref(null);
const page = ref(1);
const projectFilter = ref('');
const statusFilter = ref('');
const typeFilter = ref('');

const STATUS = {
    queued: ['Queued', '--muted'], running: ['Running', '--info'], needs_approval: ['Needs you', '--amber'], paused: ['Paused', '--amber'],
    completed: ['Completed', '--green'], failed: ['Failed', '--red'], rejected: ['Rejected', '--red'], stopped: ['Stopped', '--red'],
    waiting: ['Queued by you', '--muted'],
};
const ACTIVE = ['queued', 'running', 'needs_approval', 'paused'];
const actionError = ref('');
const handoff = ref(null);

async function openHandoff(r) {
    actionError.value = '';
    const full = await api.get(`/requests/${r.id}`).catch(() => null);
    handoff.value = (full?.approvals ?? []).filter((a) => a.kind === 'handoff').at(-1) ?? null;
    if (!handoff.value) actionError.value = `Run #${r.id} has no handoff card (it ran before handoff cards existed, or never reached the end).`;
}

async function start(r) {
    actionError.value = '';
    try {
        await store.startWaiting(r.id);
        await load();
    } catch (e) {
        actionError.value = e.message;
    }
}

async function load() {
    const params = new URLSearchParams({ page: page.value });
    if (projectFilter.value) params.set('project_id', projectFilter.value);
    if (statusFilter.value) params.set('status', statusFilter.value);
    if (typeFilter.value) params.set('type', typeFilter.value);
    const res = await api.raw(`/requests?${params}`).catch(() => ({ data: [], meta: null }));
    rows.value = res.data;
    meta.value = res.meta;
}

const view = computed(() => rows.value.map((r) => {
    const [label, v] = STATUS[r.status] ?? [r.status, '--muted'];
    return { ...r, label, color: `var(${v})`, bg: `color-mix(in srgb, var(${v}) 15%, transparent)` };
}));

// Click a run to see its input and output tokens; one open at a time.
const openId = ref(null);
function toggle(r) {
    openId.value = openId.value === r.id ? null : r.id;
}

// The run page switches to the run's project itself.
const openRun = (r) => router.push({ path: '/activity', query: { request: r.id } });

watch([projectFilter, statusFilter, typeFilter], () => { page.value = 1; load(); });
watch(page, load);
onMounted(async () => {
    if (!store.projects.length) await store.loadProjects();
    if (tab.value === 'requests') load();
});
watch(tab, (t) => { if (t === 'requests') load(); });
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <PageHeader title="Runs" sub="Every request Ghost worked on: the branch it started on (Ghost never commits or switches), the phases you picked, tokens and outcome. Handoff files stay in .aiw/runs/<id>/." />
        <div role="tablist" aria-label="Runs views" style="display: flex; gap: 4px; border-bottom: 1px solid var(--border); margin-top: -8px">
            <button
                v-for="[k, label] in TABS"
                :key="k"
                type="button"
                role="tab"
                :aria-selected="tab === k"
                style="all: unset; cursor: pointer; padding: 8px 14px; font-size: 13px; font-weight: 600; border-bottom: 2px solid transparent; margin-bottom: -1px"
                :style="tab === k ? { color: 'var(--text)', borderBottomColor: 'var(--accent)' } : { color: 'var(--muted)' }"
                @click="setTab(k)"
            >{{ label }}</button>
        </div>

        <ReviewFindingsList v-if="tab === 'findings'" v-model:project="findingsProject" />

        <template v-else>
            <p v-if="actionError" role="alert" style="margin: 0; color: var(--red); font-size: 13px">{{ actionError }}</p>

            <section class="card" aria-label="Filters" style="padding: 12px 16px; display: flex; gap: 10px; flex-wrap: wrap; align-items: center">
                <label class="sr-only" for="f-project">Project</label>
                <select id="f-project" v-model="projectFilter"><option value="">All projects</option><option v-for="p in store.projects" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                <label class="sr-only" for="f-status">Status</label>
                <select id="f-status" v-model="statusFilter"><option value="">Any status</option><option v-for="(s, k) in STATUS" :key="k" :value="k">{{ s[0] }}</option></select>
                <label class="sr-only" for="f-type">Type</label>
                <select id="f-type" v-model="typeFilter">
                    <option value="">Any type</option><option value="new_project">New project</option><option value="feature">Feature</option><option value="adjustment">Adjustment</option><option value="bugfix">Bugfix</option><option value="question">Question</option><option value="setup">Local environment</option><option value="onboarding">Onboarding</option>
                </select>
                <span style="flex-grow: 1" />
                <span style="font-size: 12px; color: var(--muted)">{{ meta?.total ?? 0 }} runs</span>
            </section>

            <section class="card" style="padding: 6px 0; overflow-x: auto">
                <table style="width: 100%; border-collapse: collapse; font-size: 13px; min-width: 1040px">
                    <thead>
                        <tr style="text-align: left; color: var(--muted)">
                            <th style="padding: 10px 16px; font-weight: 600">Request</th><th style="padding: 10px 8px; font-weight: 600">Project</th><th style="padding: 10px 8px; font-weight: 600">Type</th>
                            <th style="padding: 10px 8px; font-weight: 600">Started on</th><th style="padding: 10px 8px; font-weight: 600">Phases</th><th style="padding: 10px 8px; font-weight: 600">Steps</th><th style="padding: 10px 8px; font-weight: 600">Tokens</th>
                            <th style="padding: 10px 8px; font-weight: 600">Duration</th><th style="padding: 10px 16px; font-weight: 600">Status</th><th style="padding: 10px 16px; font-weight: 600"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="r in view" :key="r.id">
                        <tr style="border-top: 1px solid var(--border); cursor: pointer" tabindex="0" :aria-expanded="openId === r.id" title="Show input and output tokens" @click="toggle(r)" @keydown.enter.self="toggle(r)">
                            <td style="padding: 10px 16px; max-width: 360px">
                                <div style="font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ r.title }}</div>
                                <div style="font-size: 12px; color: var(--muted)">#{{ r.id }} · {{ ago(r.created_at) }}</div>
                            </td>
                            <td style="padding: 10px 8px">{{ r.project?.name }}</td>
                            <td style="padding: 10px 8px"><span class="chip">{{ r.type_label }}</span></td>
                            <td class="mono" style="padding: 10px 8px; font-size: 12px; color: var(--muted)" :title="r.start_head ?? ''">{{ r.start_branch ?? '—' }}<span v-if="r.start_head"> @ {{ r.start_head.slice(0, 7) }}</span></td>
                            <td style="padding: 10px 8px; font-size: 12px">{{ r.phases ? r.phases.join(', ') : 'full cycle' }}</td>
                            <td class="mono" style="padding: 10px 8px">{{ r.runs_count }}</td>
                            <td class="mono" style="padding: 10px 8px">{{ tokens(r.tokens) }}<span v-if="r.cost_usd" style="color: var(--muted)"> · ${{ r.cost_usd.toFixed(2) }}</span></td>
                            <td class="mono" style="padding: 10px 8px">{{ duration(r.created_at, r.updated_at) }}</td>
                            <td style="padding: 10px 16px"><span class="chip" :style="{ color: r.color, background: r.bg, borderColor: 'transparent', fontWeight: 600 }"><span class="dot" :style="{ background: r.color }" />{{ r.label }}</span></td>
                            <td style="padding: 10px 16px; white-space: nowrap">
                                <StopButton v-if="ACTIVE.includes(r.status)" :request="r" compact @stopped="load" />
                                <button v-else-if="r.status === 'waiting'" class="btn" type="button" style="min-height: 30px; padding: 0 10px; font-size: 12px" @click.stop="start(r)">Start</button>
                                <button v-else-if="r.status === 'completed' && r.type !== 'onboarding'" class="btn" type="button" style="min-height: 30px; padding: 0 10px; font-size: 12px" title="Suggested branch, commit and PR text" @click.stop="openHandoff(r)">Handoff</button>
                            </td>
                        </tr>
                        <tr v-if="openId === r.id">
                            <td colspan="10" style="padding: 14px 16px 18px; background: color-mix(in srgb, var(--muted) 7%, transparent)">
                                <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 10px">
                                    <div style="font-weight: 600">Tokens for run #{{ r.id }}</div>
                                    <button class="btn" type="button" style="min-height: 30px; padding: 0 10px; font-size: 12px" @click="openRun(r)">Open run</button>
                                </div>
                                <RunTokens :request-id="r.id" />
                            </td>
                        </tr>
                        </template>
                        <tr v-if="!view.length"><td colspan="10" style="padding: 18px 16px; color: var(--muted)">No runs yet.</td></tr>
                    </tbody>
                </table>
            </section>

            <HandoffCard v-if="handoff" :approval="handoff" readonly @close="handoff = null" />

            <div v-if="meta && meta.last_page > 1" style="display: flex; gap: 8px; justify-content: flex-end">
                <button class="btn" type="button" :disabled="page <= 1" @click="page--">Previous</button>
                <span style="align-self: center; font-size: 13px; color: var(--muted)">Page {{ page }} of {{ meta.last_page }}</span>
                <button class="btn" type="button" :disabled="page >= meta.last_page" @click="page++">Next</button>
            </div>
        </template>
    </main>
</template>
