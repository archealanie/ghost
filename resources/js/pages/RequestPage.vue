<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import PageHeader from '../components/PageHeader.vue';
import OnboardCard from '../components/OnboardCard.vue';
import { useDashboardStore } from '../stores/dashboard';
import { AGENT_NAMES, ENGINE_LABELS, TYPES, modelFor } from '../lib/agents';
import { api } from '../lib/api';

const store = useDashboardStore();
const router = useRouter();

const projectId = ref(store.projectId);
const type = ref('auto');
const body = ref('');
const mode = ref('auto');
const overrides = reactive({}); // agentKey -> { engine, tier }
const gates = reactive({ plan: true, architecture: true, review: false, merge: true });
const budget = ref('800k');
const preview = ref(null);
const counts = ref({});
const error = ref('');
const busy = ref(false);
const onboarding = ref(false);

const GATES = [
    ['plan', 'Plan and stories (BA)'],
    ['architecture', 'Architecture and ADRs'],
    ['review', 'Code review findings'],
    ['merge', 'Before commit to a branch'],
];
const TIERS = ['deep', 'standard', 'fast'];

const project = computed(() => store.projects.find((p) => p.id === projectId.value));
const enabledEngines = computed(() => store.engineList.filter((e) => e.enabled));
const budgetTokens = computed(() => {
    const m = String(budget.value).trim().toLowerCase().match(/^([\d.]+)\s*([km]?)$/);
    if (!m) return null;
    return Math.round(parseFloat(m[1]) * ({ k: 1e3, m: 1e6 }[m[2]] ?? 1));
});

const agentPayload = computed(() => (mode.value === 'manual' ? Object.fromEntries(Object.entries(overrides).filter(([, v]) => v.engine || v.tier)) : {}));

// Rows: one per step, routing comes from the backend router so the preview is what will actually run.
const rows = computed(() =>
    (preview.value?.steps ?? []).map((s, i) => {
        const agentKey = s.agent === 'developer' ? 'backend' : s.agent;
        const o = overrides[agentKey] ?? {};
        const engine = (mode.value === 'manual' && o.engine) || s.engine;
        const tier = (mode.value === 'manual' && o.tier) || s.tier;
        const out = preview.value.workflow.steps[i]?.writes ?? 'code';
        return {
            n: i + 1,
            id: s.id,
            agentKey,
            agent: (s.agent === 'developer' ? 'Backend / Frontend Dev' : AGENT_NAMES[s.agent] ?? s.agent) + (s.per_story ? ' · per story' : ''),
            out: { adr: 'ADR', architecture: 'architecture.md', onboarding: '.aiw docs' }[out] ?? out,
            engine,
            tier,
            gate: s.gate,
            when: s.when,
            engineName: engine ? (ENGINE_LABELS[engine] ?? engine) + (mode.value === 'manual' && o.engine ? '' : ' auto') : 'no engine',
            model: engine ? modelFor(store.engineList, engine, tier) : '',
        };
    }),
);

const typeCards = computed(() => [
    { id: 'auto', name: 'Ghost decides', desc: 'Picks the workflow from your description.', count: preview.value && type.value === 'auto' ? `→ ${preview.value.type_label}` : 'auto' },
    ...Object.entries(TYPES).map(([id, t]) => ({ id, ...t, count: counts.value[id] ? `${counts.value[id]} stages` : '' })),
]);

const activeGates = computed(() => GATES.filter(([id]) => gates[id]).length);
const estTokens = computed(() => `≈ ${rows.value.length * 70}k`);

let timer = null;
async function loadPreview() {
    if (!projectId.value) return (preview.value = null);
    try {
        preview.value = await api.post(`/projects/${projectId.value}/preview`, {
            body: body.value,
            type: type.value,
            engine_mode: 'auto',
            agents: agentPayload.value,
        });
    } catch (e) {
        error.value = e.message;
    }
}
watch([projectId, type, body, mode, () => JSON.stringify(overrides)], () => {
    clearTimeout(timer);
    timer = setTimeout(loadPreview, 300);
});

function setOverride(agentKey, patch) {
    overrides[agentKey] = { ...(overrides[agentKey] ?? {}), ...patch };
}

async function start() {
    error.value = '';
    if (!projectId.value) return (error.value = 'Pick a project folder first.');
    if (body.value.trim().length < 5) return (error.value = 'Describe what should be done.');
    if (!budgetTokens.value) return (error.value = 'Budget must be a number like 800k or 1.2m.');
    busy.value = true;
    try {
        await store.submitRequest({
            project: projectId.value,
            body: body.value.trim(),
            type: type.value,
            gates: { ...gates },
            budget: budgetTokens.value,
            agents: agentPayload.value,
        });
        router.push('/workflow');
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}

onMounted(async () => {
    if (!store.projects.length) await store.loadProjects();
    if (!store.engineList.length) await store.loadMeta();
    projectId.value ??= store.projects[0]?.id ?? null;
    const wf = await api.get('/workflows').catch(() => []);
    counts.value = Object.fromEntries(wf.map((w) => [w.key, w.steps.length]));
    loadPreview();
});
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <PageHeader title="New request" sub="Pick a folder and a workflow, describe the work. The router picks engines unless you override." />

        <div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: flex-start">
            <div style="flex: 2 1 560px; min-width: 0; display: flex; flex-direction: column; gap: 16px">
                <section class="card" style="padding: 18px; display: flex; flex-direction: column; gap: 12px">
                    <h2 class="lbl" style="margin: 0">1 · Project folder</h2>
                    <div v-if="store.projects.length" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 8px">
                        <button
                            v-for="p in store.projects"
                            :key="p.id"
                            type="button"
                            :aria-pressed="projectId === p.id"
                            :style="{ font: 'inherit', textAlign: 'left', cursor: 'pointer', padding: '10px 12px', borderRadius: '10px', background: 'var(--panel2)', color: 'var(--text)', border: `2px solid ${projectId === p.id ? 'var(--accent)' : 'transparent'}` }"
                            @click="projectId = p.id"
                        >
                            <div style="font-weight: 600">{{ p.name }}</div>
                            <div class="mono" style="font-size: 11px; color: var(--muted); overflow-wrap: anywhere">{{ p.path }}</div>
                        </button>
                    </div>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center">
                        <span style="font-size: 13px; color: var(--muted)">Or another folder</span>
                        <button class="btn" type="button" @click="onboarding = !onboarding">{{ onboarding ? 'Cancel' : 'Onboard a folder…' }}</button>
                    </div>
                    <OnboardCard v-if="onboarding" @done="(p) => { onboarding = false; projectId = p?.id ?? store.projectId; }" />
                </section>

                <section class="card" style="padding: 18px; display: flex; flex-direction: column; gap: 12px">
                    <h2 class="lbl" style="margin: 0">2 · Workflow type</h2>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 8px">
                        <button
                            v-for="t in typeCards"
                            :key="t.id"
                            type="button"
                            :aria-pressed="type === t.id"
                            :style="{ font: 'inherit', textAlign: 'left', cursor: 'pointer', padding: '12px', borderRadius: '10px', background: 'var(--panel2)', color: 'var(--text)', border: `2px solid ${type === t.id ? 'var(--accent)' : 'transparent'}`, display: 'flex', flexDirection: 'column', gap: '4px' }"
                            @click="type = t.id"
                        >
                            <span style="font-weight: 600">{{ t.name }}</span>
                            <span style="font-size: 12px; color: var(--muted)">{{ t.desc }}</span>
                            <span style="font-size: 12px; color: var(--accent); font-weight: 600">{{ t.count }}</span>
                        </button>
                    </div>
                </section>

                <section class="card" style="padding: 18px; display: flex; flex-direction: column; gap: 10px">
                    <label for="req" class="lbl">3 · What should be done?</label>
                    <textarea id="req" v-model="body" rows="5" placeholder="Describe the outcome you want. Ghost writes the plan and stories from this." style="width: 100%; resize: vertical; line-height: 1.5" />
                    <div style="display: flex; gap: 8px; flex-wrap: wrap">
                        <span class="chip">Markdown ok</span><span class="chip">Paste an issue or error log</span><span class="chip">Ghost reads .aiw/ memory first</span>
                    </div>
                </section>

                <section class="card" style="padding: 18px; display: flex; flex-direction: column; gap: 14px">
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap">
                        <h2 class="lbl" style="margin: 0">4 · Engine and model</h2>
                        <div role="group" aria-label="Routing mode" style="display: inline-flex; background: var(--panel2); border: 1px solid var(--border); border-radius: 10px; padding: 3px">
                            <button
                                v-for="m in ['auto', 'manual']"
                                :key="m"
                                type="button"
                                :aria-pressed="mode === m"
                                :style="{ font: 'inherit', fontSize: '13px', fontWeight: 600, minHeight: '34px', padding: '0 16px', border: 0, borderRadius: '7px', cursor: 'pointer', background: mode === m ? 'var(--accent)' : 'transparent', color: mode === m ? 'var(--accentText)' : 'var(--muted)' }"
                                @click="mode = m"
                            >
                                {{ m === 'auto' ? 'Auto' : 'Manual' }}
                            </button>
                        </div>
                    </div>
                    <p v-if="mode === 'auto'" style="margin: 0; font-size: 13px; color: var(--muted)">
                        The router picks per stage: the deep tier for architecture, review and security, standard for building, fast for docs. It bumps a tier on high complexity or a failed attempt, puts the reviewer on another vendor than the author, and falls back to the next engine when one is rate-limited or over budget.
                    </p>
                    <div v-else style="overflow-x: auto">
                        <table style="width: 100%; border-collapse: collapse; font-size: 13px; min-width: 520px">
                            <thead>
                                <tr style="text-align: left; color: var(--muted)"><th style="padding: 6px 8px; font-weight: 600">Stage</th><th style="padding: 6px 8px; font-weight: 600">Engine</th><th style="padding: 6px 8px; font-weight: 600">Tier · model</th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in rows" :key="r.n" style="border-top: 1px solid var(--border)">
                                    <td style="padding: 6px 8px; font-weight: 500">{{ r.agent }}</td>
                                    <td style="padding: 6px 8px">
                                        <select :aria-label="`Engine for ${r.agent}`" :value="r.engine" style="width: 100%" @change="setOverride(r.agentKey, { engine: $event.target.value })">
                                            <option v-for="e in enabledEngines" :key="e.key" :value="e.key">{{ e.label }}</option>
                                        </select>
                                    </td>
                                    <td style="padding: 6px 8px">
                                        <select :aria-label="`Tier for ${r.agent}`" :value="r.tier" style="width: 100%" @change="setOverride(r.agentKey, { tier: $event.target.value })">
                                            <option v-for="t in TIERS" :key="t" :value="t">{{ t }} · {{ modelFor(store.engineList, r.engine, t) }}</option>
                                        </select>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="card" style="padding: 18px; display: flex; flex-wrap: wrap; gap: 24px">
                    <fieldset style="border: 0; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 8px; flex: 1 1 260px">
                        <legend class="lbl" style="margin-bottom: 8px">5 · Stop for my approval after</legend>
                        <label v-for="[id, label] in GATES" :key="id" style="display: flex; gap: 10px; align-items: center; font-size: 13px; min-height: 28px; cursor: pointer">
                            <input v-model="gates[id]" type="checkbox" style="width: 18px; height: 18px; padding: 0" />{{ label }}
                        </label>
                    </fieldset>
                    <div style="display: flex; flex-direction: column; gap: 8px; flex: 1 1 200px">
                        <label for="budget" class="lbl">Token budget</label>
                        <input id="budget" v-model="budget" style="max-width: 160px" />
                        <span style="font-size: 12px; color: var(--muted)">Run pauses and asks when it hits the cap.</span>
                    </div>
                </section>
            </div>

            <aside class="card" aria-label="Plan preview" style="flex: 1 1 320px; min-width: 0; padding: 18px; display: flex; flex-direction: column; gap: 14px">
                <div>
                    <div class="lbl">Plan preview</div>
                    <div style="font-size: 16px; font-weight: 600; margin-top: 4px">{{ preview?.type_label ?? 'Pick a project' }} · {{ project?.name ?? 'no project' }}</div>
                </div>
                <ol style="list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column">
                    <li v-for="r in rows" :key="r.n" style="display: flex; gap: 12px; padding: 9px 0; border-top: 1px solid var(--border)">
                        <span class="mono" style="font-size: 12px; color: var(--muted); width: 18px; padding-top: 2px">{{ r.n }}</span>
                        <div style="flex-grow: 1; min-width: 0">
                            <div style="font-weight: 600; font-size: 13px">{{ r.agent }}</div>
                            <div class="mono" style="font-size: 11px; color: var(--muted)">
                                → {{ r.out }}<span v-if="r.gate && gates[r.gate === 'review' ? 'review' : r.gate]" style="color: var(--amber)"> · gate</span><span v-if="r.when"> · if security</span>
                            </div>
                        </div>
                        <span class="chip" style="align-self: flex-start">{{ r.engineName }} · {{ r.model }}</span>
                    </li>
                </ol>
                <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; background: var(--panel2); border-radius: 10px; padding: 12px">
                    <div><div class="lbl">Est. tokens</div><div style="font-weight: 700; margin-top: 2px">{{ estTokens }}</div></div>
                    <div><div class="lbl">Approval gates</div><div style="font-weight: 700; margin-top: 2px">{{ activeGates }}</div></div>
                </div>
                <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
                <button class="btn btn-p" type="button" :disabled="busy" style="width: 100%" @click="start">{{ busy ? 'Starting…' : 'Start run' }}</button>
                <RouterLink class="btn" to="/" style="width: 100%">Back to Organization</RouterLink>
            </aside>
        </div>
    </main>
</template>
