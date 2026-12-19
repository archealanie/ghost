<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import SkillsPanel from '../components/SkillsPanel.vue';
import CardSave from '../components/CardSave.vue';
import { useDashboardStore } from '../stores/dashboard';
import { AGENT_NAMES, ENGINE_LABELS, PHASES, STEP_LABELS, TYPES, modelFor, phaseColor } from '../lib/agents';
import { api } from '../lib/api';

/**
 * Tuning: how Ghost runs requests in one project. Requests start in chat; this page sets what they
 * use there: phases, approval stops, token budget and git text. Engines and models are per agent.
 */
const store = useDashboardStore();
/** 800000 → 800k, 1200000 → 1.2m: the form the budget field takes. */
const short = (n) => (n >= 1e6 ? `${+(n / 1e6).toFixed(2)}m` : `${Math.round(n / 1e3)}k`);

const projectId = ref(store.projectId);
const project = computed(() => store.projects.find((p) => p.id === projectId.value));
const type = ref('feature'); // only which workflow the agent list shows
const preset = ref('full');
const custom = ref([]);
const gates = reactive({});
const budget = ref('');
const suggestGit = ref(true);
const preview = ref(null);
const defaults = ref({ gates: {}, budget: 800000 });
const error = ref(''); // loading the agent preview
// Each card saves on its own: phases; approval stops, budget and git.
const cards = reactive({
    phases: { clean: '', busy: false, saved: false, error: '' },
    run: { clean: '', busy: false, saved: false, error: '' },
});

const GATES = [
    ['design', 'Choose a UI design (new projects)'],
    ['plan', 'Plan and stories (BA)'],
    ['architecture', 'Architecture and ADRs'],
    ['environment', 'Docker and database setup (new projects)'],
    ['review', 'Code review findings'],
    ['handoff', 'Ready for you (suggestions card)'],
];

// The project's saved tuning, card by card, as the form shows it; dirty compares against it.
const load = {
    phases(p) {
        preset.value = p?.default_phases?.preset ?? 'full';
        custom.value = p?.default_phases?.preset === 'custom' ? (p.default_phases.steps ?? []) : [];
    },
    run(p) {
        for (const [id] of GATES) gates[id] = p?.run_defaults?.gates?.[id] ?? defaults.value.gates[id] ?? false;
        const b = p?.run_defaults?.budget_tokens;
        budget.value = b ? short(b) : '';
        suggestGit.value = p?.suggest_git !== false;
    },
};
const snap = {
    phases: () => JSON.stringify([preset.value, custom.value]),
    run: () => JSON.stringify([{ ...gates }, budget.value.trim(), suggestGit.value]),
};
const pick = ({ busy, saved, error }) => ({ busy, saved, error });
const dirty = (card) => cards[card].clean !== snap[card]();
function discard(card) {
    load[card](project.value);
    cards[card].clean = snap[card]();
    cards[card].error = '';
}
function reset() {
    for (const card of Object.keys(cards)) discard(card);
}
watch(projectId, () => {
    reset();
    loadPreview();
});

const budgetTokens = computed(() => {
    const v = String(budget.value).trim().toLowerCase();
    if (!v) return null;
    const m = v.match(/^([\d.]+)\s*([km]?)$/);
    return m ? Math.round(parseFloat(m[1]) * ({ k: 1e3, m: 1e6 }[m[2]] ?? 1)) : NaN;
});

const stepIds = computed(() => (preview.value?.steps ?? []).map((s) => s.id));
const presets = computed(() => preview.value?.presets ?? []);
const selectedIds = computed(() => {
    if (preset.value === 'custom') return custom.value.length === stepIds.value.length ? null : custom.value;
    const p = presets.value.find((x) => x.key === preset.value);
    return p?.steps ?? null;
});
const isSelected = (id) => !selectedIds.value || selectedIds.value.includes(id);
// The saved option you are changing: ticking a step on it turns the ticks into Custom,
// and offers to update that option (or save the ticks as a new one).
const editingFrom = ref(null);
function pickPreset(key) {
    if (key === 'custom' && !custom.value.length) custom.value = stepIds.value.filter(isSelected);
    editingFrom.value = null;
    preset.value = key;
}
function toggleStep(id) {
    const from = presets.value.find((p) => p.key === preset.value && p.saved);
    if (from) editingFrom.value = from;
    const base = preset.value === 'custom' ? custom.value : stepIds.value.filter(isSelected);
    custom.value = base.includes(id) ? base.filter((x) => x !== id) : stepIds.value.filter((x) => base.includes(x) || x === id);
    preset.value = 'custom';
}
function editSteps() {
    editingFrom.value = current.value;
    custom.value = stepIds.value.filter(isSelected);
    preset.value = 'custom';
}
// Saved run options: save the ticked steps under a name, rename or delete one you saved.
const current = computed(() => presets.value.find((p) => p.key === preset.value) ?? null);
const optionName = ref('');
const renaming = ref(false);
const confirmDelete = ref(false);
const optionError = ref('');
const optionBusy = ref(false);
watch(preset, (key) => {
    if (key !== 'custom') editingFrom.value = null;
    renaming.value = false;
    confirmDelete.value = false;
    optionError.value = '';
});
async function optionCall(fn) {
    optionBusy.value = true;
    optionError.value = '';
    try {
        await fn();
    } catch (e) {
        optionError.value = e.message;
    } finally {
        optionBusy.value = false;
    }
}
const saveOption = () =>
    optionCall(async () => {
        const name = optionName.value.trim();
        if (!name || !custom.value.length) return;
        const key = await store.savePhasePreset(name, custom.value);
        await loadPreview();
        optionName.value = '';
        if (key) preset.value = key;
    });
// The option keeps steps of other workflows (a saved option covers every workflow); only this workflow's ticks change.
const updateSteps = () =>
    optionCall(async () => {
        const from = editingFrom.value;
        if (!from?.id || !custom.value.length) return;
        const others = (from.steps ?? []).filter((s) => !stepIds.value.includes(s));
        await store.updatePhasePresetSteps(from.id, [...others, ...custom.value]);
        await loadPreview();
        editingFrom.value = null;
        preset.value = from.key;
    });
const editedSame = computed(() => {
    const from = editingFrom.value;
    if (!from) return false;
    const was = stepIds.value.filter((s) => (from.steps ?? []).includes(s));
    return was.length === custom.value.length && was.every((s) => custom.value.includes(s));
});
const startRename = () => {
    optionName.value = current.value?.label ?? '';
    renaming.value = true;
};
const renameOption = () =>
    optionCall(async () => {
        const name = optionName.value.trim();
        if (!name || !current.value?.id) return;
        await store.renamePhasePreset(current.value.id, name);
        await loadPreview();
        renaming.value = false;
        optionName.value = '';
    });
const deleteOption = () =>
    optionCall(async () => {
        if (!current.value?.id) return;
        const steps = current.value.steps ?? [];
        await store.deletePhasePreset(current.value.id);
        await loadPreview();
        // Keep the same ticks, now as Custom, so nothing you picked changes under you.
        custom.value = steps;
        preset.value = 'custom';
    });


function agentName(r) {
    const own = r.agentKey === 'backend' ? null : store.agents.find((a) => a.key === r.agentKey)?.name;
    return own ? `${own}${r.agent.endsWith(' · per story') ? ' · per story' : ''}` : r.agent;
}

const rows = computed(() =>
    (preview.value?.steps ?? []).map((s, i) => {
        const agentKey = s.agent === 'developer' ? 'backend' : s.agent;
        return {
            n: i + 1,
            id: s.id,
            agentKey,
            agent: (s.agent === 'developer' ? 'Backend / Frontend Dev' : AGENT_NAMES[s.agent] ?? s.agent) + (s.per_story ? ' · per story' : ''),
            gate: s.gate,
            engineName: s.engine ? (ENGINE_LABELS[s.engine] ?? s.engine) : 'no engine',
            model: s.engine ? modelFor(store.engineList, s.engine, s.tier) : '',
            selected: isSelected(s.id),
        };
    }),
);

// Every agent, by phase: the steps it runs for the shown type, or why it does not run.
const PHASE_NAMES = { PLAN: 'Plan', BUILD: 'Build', VERIFY: 'Verify', SHIP: 'Ship' };
const stepsOfAgent = (key) => rows.value.filter((r) => (r.agentKey === 'backend' ? ['backend', 'frontend'] : [r.agentKey]).includes(key));
const phaseList = computed(() => {
    const known = PHASES.flatMap((p) => p.keys);
    const others = store.agents.map((a) => a.key).filter((k) => !known.includes(k));
    return [...PHASES, ...(others.length ? [{ name: 'Other', keys: others, color: 'var(--muted)' }] : [])].map((p) => ({
        name: PHASE_NAMES[p.name] ?? p.name,
        color: p.color,
        agents: p.keys.map((key) => {
            const steps = stepsOfAgent(key);
            const on = steps.filter((r) => r.selected);
            const agent = store.agents.find((a) => a.key === key);
            return {
                key,
                name: agent?.name ?? AGENT_NAMES[key] ?? key,
                state: agent && agent.enabled === false ? 'disabled' : on.length ? 'on' : steps.length ? 'skipped' : 'unused',
                steps: on,
                skills: store.skillsProject === projectId.value ? store.skills.filter((x) => x.enabled && x.agents.includes(key)).map((x) => x.name) : [],
            };
        }),
    }));
});

const TYPE_TABS = Object.entries(TYPES).filter(([id]) => id !== 'question');
const showSteps = ref(false);
watch(preset, (key) => key === 'custom' && (showSteps.value = true), { immediate: true });

async function loadPreview() {
    if (!projectId.value) return (preview.value = null);
    try {
        preview.value = await api.post(`/projects/${projectId.value}/preview`, { body: '', type: type.value, engine_mode: 'auto', agents: {} });
    } catch (e) {
        error.value = e.message;
    }
}
watch(type, loadPreview);

const patches = {
    phases() {
        if (preset.value === 'custom' && !custom.value.length) throw new Error('Tick at least one step.');
        return { default_phases: { preset: preset.value, steps: preset.value === 'custom' ? custom.value : null } };
    },
    run() {
        if (Number.isNaN(budgetTokens.value)) throw new Error('Budget must be a number like 800k or 1.2m, or empty for auto.');
        if (budgetTokens.value !== null && budgetTokens.value < 10000) throw new Error('Budget must be at least 10k tokens.');
        // Only stops that differ from Ghost's default are kept, so a later change of the default still applies.
        const changed = Object.fromEntries(GATES.map(([id]) => [id, !!gates[id]]).filter(([id, v]) => v !== !!defaults.value.gates[id]));
        return { run_defaults: { gates: changed, budget_tokens: budgetTokens.value }, suggest_git: suggestGit.value };
    },
};
async function save(card) {
    const c = cards[card];
    c.error = '';
    c.busy = true;
    try {
        await store.updateProject(projectId.value, patches[card]());
        c.clean = snap[card]();
        c.saved = true;
        setTimeout(() => (c.saved = false), 2000);
    } catch (e) {
        c.error = e.message;
    } finally {
        c.busy = false;
    }
}

onMounted(async () => {
    if (!store.projects.length) await store.loadProjects();
    if (!store.engineList.length) await store.loadMeta();
    const s = await api.get('/settings').catch(() => null);
    // Ghost-wide values from Settings: what this project uses where it changes nothing.
    if (s) defaults.value = { gates: s.values?.gates ?? {}, budget: s.values?.default_budget_tokens ?? 800000 };
    projectId.value ??= store.projects[0]?.id ?? null;
    reset();
    loadPreview();
});
</script>
<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <PageHeader title="Tuning" sub="How Ghost runs requests in this project. Requests you start in chat use these settings." />

        <div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: flex-start">
            <div style="flex: 2 1 560px; min-width: 0; display: flex; flex-direction: column; gap: 16px">
                <section class="card" style="padding: 18px; display: flex; flex-direction: column; gap: 6px">
                    <label for="project" class="lbl">Project</label>
                    <select id="project" v-model="projectId">
                        <option v-if="!store.projects.length" :value="null" disabled>No projects yet</option>
                        <option v-for="p in store.projects" :key="p.id" :value="p.id">{{ p.name }} · {{ p.path }}</option>
                    </select>
                </section>

                <!-- Phases: a preset, with the single steps on demand -->
                <section class="card" aria-label="Phases" style="padding: 18px; display: flex; flex-direction: column; gap: 12px">
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap">
                        <h2 class="lbl" style="margin: 0">Phases</h2>
                        <button type="button" class="linkbtn" :aria-expanded="showSteps" aria-controls="steps" @click="showSteps = !showSteps">{{ showSteps ? 'Hide steps' : `Customize steps (${rows.filter((r) => r.selected).length} of ${rows.length})` }}</button>
                    </div>
                    <div role="group" aria-label="Phase presets" style="display: flex; gap: 6px; flex-wrap: wrap">
                        <button v-for="p in [...presets, { key: 'custom', label: 'Custom' }]" :key="p.key" type="button" class="pill" :class="{ on: preset === p.key }" :aria-pressed="preset === p.key" @click="pickPreset(p.key)">
                            <svg v-if="p.saved" width="11" height="11" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" style="flex: none"><path d="M6 3h12a1 1 0 0 1 1 1v17l-7-4-7 4V4a1 1 0 0 1 1-1z" /></svg>{{ p.label }}<span v-if="p.saved" class="sr-only"> (saved)</span>
                        </button>
                    </div>

                    <div v-if="showSteps" id="steps" style="display: flex; flex-direction: column; gap: 10px">
                        <fieldset style="border: 0; padding: 0; margin: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 6px">
                            <legend class="sr-only">Steps</legend>
                            <label v-for="r in rows" :key="r.id" class="step" :class="{ on: r.selected }">
                                <input type="checkbox" :checked="r.selected" style="width: 16px; height: 16px; padding: 0; flex: none" @change="toggleStep(r.id)" />
                                <span style="display: flex; flex-direction: column; min-width: 0">
                                    <span style="font-size: 13px; font-weight: 600">{{ STEP_LABELS[r.id] ?? r.id }}</span>
                                    <span style="display: flex; align-items: center; gap: 6px; font-size: 11.5px; color: var(--muted); min-width: 0">
                                        <span class="dot" aria-hidden="true" :style="{ background: phaseColor(r.agentKey) }" /><span style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ agentName(r) }}</span>
                                    </span>
                                </span>
                            </label>
                        </fieldset>
                        <p style="margin: 0; font-size: 12px; color: var(--muted)">Unticked steps do not run. Review, test and security then read the working-tree diff.</p>

                        <!-- Saved options: save the ticks under a name, or change one you saved. -->
                        <div v-if="preset === 'custom' && custom.length && editingFrom" class="opt" style="border-color: color-mix(in srgb, var(--accent) 45%, var(--border))">
                            <span style="font-size: 13px; flex: 1 1 220px">Changing <strong>“{{ editingFrom.label }}”</strong>. Requests already sent keep their steps.</span>
                            <button type="button" class="btn btn-p" style="min-height: 32px" :disabled="optionBusy || editedSame" @click="updateSteps">Update “{{ editingFrom.label }}”</button>
                            <button type="button" class="btn" style="min-height: 32px" :disabled="optionBusy" @click="pickPreset(editingFrom.key)">Cancel</button>
                        </div>
                        <div v-if="preset === 'custom' && custom.length" class="opt">
                            <label for="option-name" style="font-size: 12px; color: var(--muted)">{{ editingFrom ? 'Or save as a new option' : 'Save as an option' }}</label>
                            <input id="option-name" v-model="optionName" maxlength="60" placeholder="e.g. Spec + implement" style="flex: 1 1 180px; min-width: 0; height: 32px; padding: 0 10px" @keydown.enter.prevent="saveOption" />
                            <button type="button" class="btn btn-p" style="min-height: 32px" :disabled="optionBusy || !optionName.trim()" @click="saveOption">Save</button>
                        </div>
                        <div v-else-if="current?.saved" class="opt">
                            <template v-if="renaming">
                                <label for="option-rename" class="sr-only">New name</label>
                                <input id="option-rename" v-model="optionName" maxlength="60" style="flex: 1 1 180px; min-width: 0; height: 32px; padding: 0 10px" @keydown.enter.prevent="renameOption" @keydown.esc="renaming = false" />
                                <button type="button" class="btn btn-p" style="min-height: 32px" :disabled="optionBusy || !optionName.trim()" @click="renameOption">Save name</button>
                                <button type="button" class="btn" style="min-height: 32px" @click="renaming = false">Cancel</button>
                            </template>
                            <template v-else-if="confirmDelete">
                                <span style="font-size: 13px; flex: 1 1 auto">Delete “{{ current.label }}”? Requests already sent keep their steps.</span>
                                <button type="button" class="btn" style="min-height: 32px; color: var(--red); border-color: var(--red)" :disabled="optionBusy" @click="deleteOption">Delete</button>
                                <button type="button" class="btn" style="min-height: 32px" @click="confirmDelete = false">Cancel</button>
                            </template>
                            <template v-else>
                                <span style="font-size: 12px; color: var(--muted); flex: 1 1 auto">Your saved option, in every project</span>
                                <button type="button" class="btn" style="min-height: 30px; font-size: 12px" @click="editSteps">Edit steps</button>
                                <button type="button" class="btn" style="min-height: 30px; font-size: 12px" @click="startRename">Rename</button>
                                <button type="button" class="btn" style="min-height: 30px; font-size: 12px; color: var(--red)" @click="confirmDelete = true">Delete</button>
                            </template>
                        </div>
                        <p v-if="optionError" role="alert" style="margin: 0; color: var(--red); font-size: 12px">{{ optionError }}</p>
                    </div>
                    <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 12px">{{ error }}</p>
                    <CardSave label="Save phases" :dirty="dirty('phases')" v-bind="pick(cards.phases)" @save="save('phases')" @discard="discard('phases')" />
                </section>

                <SkillsPanel :project-id="projectId" />

                <section class="card" style="padding: 18px; display: flex; flex-wrap: wrap; gap: 24px">
                    <fieldset style="border: 0; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 4px; flex: 1 1 260px">
                        <legend class="lbl" style="margin-bottom: 8px">Stop for my approval after</legend>
                        <label v-for="[id, label] in GATES" :key="id" style="display: flex; gap: 10px; align-items: center; font-size: 13px; min-height: 28px; cursor: pointer">
                            <input v-model="gates[id]" type="checkbox" style="width: 16px; height: 16px; padding: 0" />{{ label }}
                        </label>
                    </fieldset>
                    <div style="display: flex; flex-direction: column; gap: 14px; flex: 1 1 220px">
                        <div style="display: flex; flex-direction: column; gap: 6px">
                            <label for="budget" class="lbl">Token budget per request</label>
                            <input id="budget" v-model="budget" :placeholder="`auto (${short(defaults.budget)})`" style="max-width: 180px" />
                            <span style="font-size: 12px; color: var(--muted)">The run pauses and asks at the cap. Empty: {{ short(defaults.budget) }}, raised by Ghost to fit the stories.</span>
                        </div>
                        <div style="display: flex; flex-direction: column; gap: 6px">
                            <span class="lbl">Git</span>
                            <label style="display: flex; gap: 8px; align-items: center; cursor: pointer; font-size: 13px">
                                <input v-model="suggestGit" type="checkbox" style="width: 16px; height: 16px; padding: 0" />Suggest branch, commit and PR text at the end
                            </label>
                            <span style="font-size: 12px; color: var(--muted)">Ghost never commits, branches or pushes.</span>
                        </div>
                    </div>
                    <CardSave label="Save" :dirty="dirty('run')" v-bind="pick(cards.run)" @save="save('run')" @discard="discard('run')" />
                </section>

                <section class="card" style="padding: 14px 18px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap">
                    <span style="font-size: 13px; color: var(--muted)">Engine and model are set per agent; Auto lets the router pick.</span>
                    <span style="display: flex; gap: 8px">
                        <RouterLink to="/agents" class="btn">Agents</RouterLink>
                        <RouterLink to="/engines" class="btn">Engines</RouterLink>
                    </span>
                </section>

            </div>

            <aside class="card" aria-label="Agents by phase" style="flex: 1 1 300px; min-width: 0; padding: 18px; display: flex; flex-direction: column; gap: 14px; position: sticky; top: 16px">
                <div style="display: flex; flex-direction: column; gap: 8px">
                    <div class="lbl">Agents</div>
                    <div role="group" aria-label="Show agents for" style="display: flex; gap: 4px; flex-wrap: wrap">
                        <button v-for="[id, t] in TYPE_TABS" :key="id" type="button" class="pill sm" :class="{ on: type === id }" :aria-pressed="type === id" @click="type = id">{{ t.name }}</button>
                    </div>
                </div>
                <div style="display: flex; flex-direction: column; gap: 12px">
                    <div v-for="ph in phaseList" :key="ph.name" style="display: flex; flex-direction: column; gap: 2px">
                        <div style="display: flex; align-items: center; gap: 6px; font-size: 11px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; margin-bottom: 2px" :style="{ color: ph.color }">
                            <span class="dot" aria-hidden="true" :style="{ background: ph.color }" />{{ ph.name }}
                        </div>
                        <div v-for="a in ph.agents" :key="a.key" class="agent" :class="a.state">
                            <span style="display: flex; flex-direction: column; min-width: 0">
                                <span style="font-size: 13px; font-weight: 600">{{ a.name }}</span>
                                <span v-if="a.skills.length" style="font-size: 11px; color: var(--accent)" :title="a.skills.join(', ')">{{ a.skills.length }} skill{{ a.skills.length === 1 ? '' : 's' }}: {{ a.skills.join(', ') }}</span>
                            </span>
                            <span v-if="a.state === 'on'" style="font-size: 11.5px; color: var(--muted); text-align: right">
                                <span v-for="(r, i) in a.steps" :key="r.id" :title="`${r.engineName} · ${r.model}`">{{ i ? ', ' : '' }}{{ STEP_LABELS[r.id] ?? r.id }}<span v-if="r.gate && gates[r.gate]" style="color: var(--amber)"> · asks you</span></span>
                                <span style="display: block">{{ a.steps[0].engineName }}</span>
                            </span>
                            <span v-else style="font-size: 11.5px; color: var(--muted)">{{ { skipped: 'skipped', unused: 'not used', disabled: 'off' }[a.state] }}</span>
                        </div>
                    </div>
                </div>
            </aside>
        </div>
    </main>
</template>

<style scoped>
.pill { font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; min-height: 32px; padding: 0 12px; border-radius: 999px; border: 1px solid var(--border); background: var(--panel2); color: var(--muted); display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
.pill.on { background: var(--accent); border-color: var(--accent); color: var(--accentText); }
.step { display: flex; gap: 10px; align-items: center; padding: 7px 10px; border-radius: 10px; cursor: pointer; border: 1px solid var(--border); opacity: 0.6; }
.step.on { opacity: 1; border-color: color-mix(in srgb, var(--accent) 55%, var(--border)); background: color-mix(in srgb, var(--accent) 8%, var(--panel2)); }
.opt { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; padding: 8px 10px; border-radius: 10px; background: var(--panel2); border: 1px solid transparent; }
.adv { font: inherit; width: 100%; display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 16px 18px; background: none; border: 0; color: inherit; cursor: pointer; border-radius: inherit; }
.agent { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; padding: 5px 8px; border-radius: 8px; }
.agent.on { background: color-mix(in srgb, var(--accent) 8%, transparent); }
.agent.skipped, .agent.unused, .agent.disabled { opacity: 0.5; }
.pill.sm { min-height: 28px; font-size: 12px; padding: 0 10px; }
.linkbtn { font: inherit; font-size: 12.5px; font-weight: 600; color: var(--accent); background: none; border: 0; padding: 4px 0; cursor: pointer; }
</style>
