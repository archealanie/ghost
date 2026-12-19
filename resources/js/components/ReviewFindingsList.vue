<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { ENGINE_LABELS, STEP_LABELS } from '../lib/agents';
import { ago } from '../lib/format';
import { api } from '../lib/api';
import { VERDICTS, isCleared, loadCleared } from '../lib/reviews';
import { useDashboardStore } from '../stores/dashboard';
import RoundReader from './RoundReader.vue';

// Runs page, Review findings tab: every review round across requests, newest first, a page at a time.
// The list carries verdicts and first findings only; Read loads the full output of one round.
const props = defineProps({ project: { type: [Number, String], default: '' } });
const emit = defineEmits(['update:project']);

const store = useDashboardStore();
const rows = ref([]);
const meta = ref(null);
const page = ref(1);
const filter = ref('');
const loading = ref(false);
const error = ref('');
const open = ref(null);
const cleared = ref(loadCleared());

const projectFilter = computed({
    get: () => (props.project ? Number(props.project) : ''),
    set: (v) => emit('update:project', v),
});

const FILTERS = [
    ['', 'All rounds'],
    ['sent_back', 'Sent back'],
    ['passed', 'Passed'],
    ['failed', 'Failed'],
    ['stopped', 'Stopped'],
];

async function load() {
    loading.value = true;
    error.value = '';
    const params = new URLSearchParams({ page: page.value });
    if (projectFilter.value) params.set('project_id', projectFilter.value);
    if (filter.value) params.set('filter', filter.value);
    try {
        const res = await api.raw(`/review-findings?${params}`);
        rows.value = res.data;
        meta.value = res.meta;
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

const view = computed(() =>
    rows.value.map((r) => ({
        ...r,
        v: r.verdict,
        ...(VERDICTS[r.verdict] ?? VERDICTS.done),
        n: r.round,
        title: r.agent_name ?? STEP_LABELS[r.step] ?? r.step,
        engine: [ENGINE_LABELS[r.engine] ?? r.engine, r.model].filter(Boolean).join(' · '),
        cleared: isCleared(cleared.value, r),
    })),
);

// Consecutive rounds of the same request share one header.
const groups = computed(() => {
    const out = [];
    for (const r of view.value) {
        const last = out.at(-1);
        if (last && last.id === r.work_request_id) last.rounds.push(r);
        else out.push({ id: r.work_request_id, title: r.request_title, project: r.project_name, rounds: [r] });
    }
    return out;
});

watch([projectFilter, filter], () => {
    if (page.value === 1) load();
    else page.value = 1;
});
watch(page, load);
onMounted(load);
</script>

<template>
    <section class="card" aria-label="Review findings filters" style="padding: 12px 16px; display: flex; gap: 10px; flex-wrap: wrap; align-items: center">
        <label class="sr-only" for="rf-project">Project</label>
        <select id="rf-project" v-model="projectFilter"><option value="">All projects</option><option v-for="p in store.projects" :key="p.id" :value="p.id">{{ p.name }}</option></select>
        <div role="radiogroup" aria-label="Outcome" style="display: flex; gap: 6px; flex-wrap: wrap">
            <button v-for="[k, label] in FILTERS" :key="k" type="button" role="radio" :aria-checked="filter === k" class="btn" style="min-height: 32px; padding: 0 12px; font-size: 12px" :style="filter === k ? { borderColor: 'var(--accent)', color: 'var(--text)', background: 'color-mix(in srgb, var(--accent) 14%, var(--panel2))' } : {}" @click="filter = k">{{ label }}</button>
        </div>
        <span style="flex-grow: 1" />
        <span style="font-size: 12px; color: var(--muted)">{{ meta?.total ?? 0 }} rounds</span>
    </section>

    <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>

    <section v-for="g in groups" :key="`${g.id}-${g.rounds[0].id}`" class="card" :aria-label="`Request ${g.id}`" style="padding: 14px 16px; display: flex; flex-direction: column; gap: 10px">
        <header style="display: flex; align-items: baseline; gap: 8px; min-width: 0">
            <span style="font-weight: 600; font-size: 14px; flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ g.title }}</span>
            <span style="font-size: 12px; color: var(--muted); flex: none">#{{ g.id }}<span v-if="g.project"> · {{ g.project }}</span></span>
        </header>
        <ol style="margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 8px">
            <li v-for="r in g.rounds" :key="r.id" style="display: flex; flex-direction: column; gap: 6px; padding: 10px 12px; border-radius: 8px; background: var(--panel2)" :style="{ borderLeft: `3px solid ${r.color}` }">
                <div style="display: flex; align-items: center; gap: 8px">
                    <span class="mono" style="font-size: 11px; color: var(--muted)">#{{ r.n }}</span>
                    <span style="font-size: 13px; font-weight: 600; flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ r.title }}</span>
                    <span v-if="r.cleared" class="chip" style="font-size: 11px; padding: 0 7px" title="Cleared from the Organization card">cleared</span>
                    <span style="font-size: 11px; font-weight: 700; flex: none" :style="{ color: r.color }">{{ r.text }}</span>
                </div>
                <ul v-if="r.findings.length" style="margin: 0; padding-left: 16px; font-size: 12.5px; display: flex; flex-direction: column; gap: 2px">
                    <li v-for="(f, i) in r.findings" :key="i">{{ f }}</li>
                </ul>
                <div style="display: flex; align-items: center; gap: 8px; font-size: 11px; color: var(--muted)">
                    <span style="flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ r.engine }}{{ r.at ? ` · ${ago(r.at)}` : '' }}{{ r.reworked_by ? ` · ${r.reworked_by} reworked it next` : '' }}</span>
                    <button type="button" class="btn" style="min-height: 26px; padding: 0 10px; font-size: 12px; flex: none" :aria-label="`Read round ${r.n} of request ${g.id}`" @click="open = r">Read</button>
                </div>
            </li>
        </ol>
    </section>

    <p v-if="!loading && !error && !groups.length" class="card" style="margin: 0; padding: 18px 16px; color: var(--muted); font-size: 13px">No review rounds{{ filter ? ' match this filter' : ' yet' }}.</p>

    <div v-if="meta && meta.last_page > 1" style="display: flex; gap: 8px; justify-content: flex-end">
        <button class="btn" type="button" :disabled="page <= 1" @click="page--">Previous</button>
        <span style="align-self: center; font-size: 13px; color: var(--muted)">Page {{ page }} of {{ meta.last_page }}</span>
        <button class="btn" type="button" :disabled="page >= meta.last_page" @click="page++">Next</button>
    </div>

    <RoundReader v-if="open" :round="open" @close="open = null" />
</template>
