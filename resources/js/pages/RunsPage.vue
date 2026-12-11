<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import PageHeader from '../components/PageHeader.vue';
import { useDashboardStore } from '../stores/dashboard';
import { api } from '../lib/api';
import { ago, duration, tokens } from '../lib/format';

const store = useDashboardStore();
const router = useRouter();
const rows = ref([]);
const meta = ref(null);
const page = ref(1);
const projectFilter = ref('');
const statusFilter = ref('');
const typeFilter = ref('');

const STATUS = {
    queued: ['Queued', '--muted'], running: ['Running', '--blue'], needs_approval: ['Needs you', '--amber'], paused: ['Paused', '--amber'],
    completed: ['Completed', '--green'], failed: ['Failed', '--red'], rejected: ['Rejected', '--red'], stopped: ['Stopped', '--red'],
};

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

async function openRun(r) {
    if (r.project_id !== store.projectId) await store.selectProject(r.project_id);
    router.push('/workflow');
}

watch([projectFilter, statusFilter, typeFilter], () => { page.value = 1; load(); });
watch(page, load);
onMounted(async () => {
    if (!store.projects.length) await store.loadProjects();
    load();
});
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <PageHeader title="Runs" sub="Every request Ghost worked on, with its branch, tokens and outcome. Handoff files stay in .aiw/runs/<id>/." />

        <section class="card" aria-label="Filters" style="padding: 12px 16px; display: flex; gap: 10px; flex-wrap: wrap; align-items: center">
            <label class="sr-only" for="f-project">Project</label>
            <select id="f-project" v-model="projectFilter"><option value="">All projects</option><option v-for="p in store.projects" :key="p.id" :value="p.id">{{ p.name }}</option></select>
            <label class="sr-only" for="f-status">Status</label>
            <select id="f-status" v-model="statusFilter"><option value="">Any status</option><option v-for="(s, k) in STATUS" :key="k" :value="k">{{ s[0] }}</option></select>
            <label class="sr-only" for="f-type">Type</label>
            <select id="f-type" v-model="typeFilter">
                <option value="">Any type</option><option value="new_project">New project</option><option value="feature">Feature</option><option value="adjustment">Adjustment</option><option value="bugfix">Bugfix</option><option value="onboarding">Onboarding</option>
            </select>
            <span style="flex-grow: 1" />
            <span style="font-size: 12px; color: var(--muted)">{{ meta?.total ?? 0 }} runs</span>
        </section>

        <section class="card" style="padding: 6px 0; overflow-x: auto">
            <table style="width: 100%; border-collapse: collapse; font-size: 13px; min-width: 860px">
                <thead>
                    <tr style="text-align: left; color: var(--muted)">
                        <th style="padding: 10px 16px; font-weight: 600">Request</th><th style="padding: 10px 8px; font-weight: 600">Project</th><th style="padding: 10px 8px; font-weight: 600">Type</th>
                        <th style="padding: 10px 8px; font-weight: 600">Branch</th><th style="padding: 10px 8px; font-weight: 600">Steps</th><th style="padding: 10px 8px; font-weight: 600">Tokens</th>
                        <th style="padding: 10px 8px; font-weight: 600">Duration</th><th style="padding: 10px 16px; font-weight: 600">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in view" :key="r.id" style="border-top: 1px solid var(--border); cursor: pointer" tabindex="0" @click="openRun(r)" @keydown.enter="openRun(r)">
                        <td style="padding: 10px 16px; max-width: 360px">
                            <div style="font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ r.title }}</div>
                            <div style="font-size: 12px; color: var(--muted)">#{{ r.id }} · {{ ago(r.created_at) }}</div>
                        </td>
                        <td style="padding: 10px 8px">{{ r.project?.name }}</td>
                        <td style="padding: 10px 8px"><span class="chip">{{ r.type_label }}</span></td>
                        <td class="mono" style="padding: 10px 8px; font-size: 12px; color: var(--muted)">{{ r.branch ?? '—' }}</td>
                        <td class="mono" style="padding: 10px 8px">{{ r.runs_count }}</td>
                        <td class="mono" style="padding: 10px 8px">{{ tokens(r.tokens) }}<span v-if="r.cost_usd" style="color: var(--muted)"> · ${{ r.cost_usd.toFixed(2) }}</span></td>
                        <td class="mono" style="padding: 10px 8px">{{ duration(r.created_at, r.updated_at) }}</td>
                        <td style="padding: 10px 16px"><span class="chip" :style="{ color: r.color, background: r.bg, borderColor: 'transparent', fontWeight: 600 }"><span class="dot" :style="{ background: r.color }" />{{ r.label }}</span></td>
                    </tr>
                    <tr v-if="!view.length"><td colspan="8" style="padding: 18px 16px; color: var(--muted)">No runs yet.</td></tr>
                </tbody>
            </table>
        </section>

        <div v-if="meta && meta.last_page > 1" style="display: flex; gap: 8px; justify-content: flex-end">
            <button class="btn" type="button" :disabled="page <= 1" @click="page--">Previous</button>
            <span style="align-self: center; font-size: 13px; color: var(--muted)">Page {{ page }} of {{ meta.last_page }}</span>
            <button class="btn" type="button" :disabled="page >= meta.last_page" @click="page++">Next</button>
        </div>
    </main>
</template>
