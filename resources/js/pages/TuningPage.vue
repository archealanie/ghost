<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import ProcessFlow from '../components/ProcessFlow.vue';
import { useDashboardStore } from '../stores/dashboard';
import { AGENT_NAMES, STEP_LABELS, TYPES, phaseColor } from '../lib/agents';
import { api } from '../lib/api';

/**
 * Tuning: the phase options you pick from in chat, and the process each request type goes through.
 * It belongs to no project: which option a request uses is chosen in chat, per request. Clicking an
 * option here only shows it; "Edit steps" changes it. Full cycle is every step, so it cannot be edited.
 */
const store = useDashboardStore();
const TABS = Object.entries(TYPES).filter(([id]) => !['question', 'setup'].includes(id));
const DEVELOPERS = ['backend', 'frontend'];

const type = ref('feature');
const preview = ref(null);
const gates = ref({}); // Ghost's approval stops, from Settings
const error = ref(''); // loading the flow

// An option is its steps (null = all) and who does the build steps. One option covers every request
// type, so steps of the types you are not looking at are kept when you change it.
const presets = computed(() => store.phasePresets);
const active = ref('full'); // the highlighted option, or 'custom'
const current = computed(() => presets.value.find((p) => p.key === active.value) ?? null);
const stepIds = computed(() => (preview.value?.steps ?? []).map((s) => s.id));
const workflowIds = ref([]);
const allIds = computed(() => [...new Set([...workflowIds.value, ...stepIds.value])]);
const contentOf = (p) => ({ steps: [...(p?.steps ?? allIds.value)], developers: p?.developers?.length ? [...p.developers] : [...DEVELOPERS] });

// The ticks being edited; null = only looking, no checkboxes. Editing a built-in option turns into Custom
// with the first change. Custom keeps its ticks while this page is open; saving gives them a name.
const draft = ref(null);
const custom = ref(null);
let before = null; // the option and custom ticks before "Edit steps", for Cancel
const shown = computed(() => draft.value ?? (active.value === 'custom' ? custom.value : null) ?? contentOf(current.value));
const isSelected = (id) => shown.value.steps.includes(id);
const same = (a, b) => [...a].sort().join() === [...b].sort().join();
const changed = computed(() => {
    const was = contentOf(current.value);
    return !same(was.steps, shown.value.steps) || !same(was.developers, shown.value.developers);
});

function pickPreset(key) {
    if (key === active.value) return;
    if (key === 'custom') {
        // Moving an edit to Custom goes on editing; otherwise Custom starts from the option you were on.
        custom.value = draft.value ?? custom.value ?? shown.value;
        active.value = 'custom';
        return;
    }
    if (active.value === 'custom') custom.value = shown.value;
    draft.value = null;
    active.value = key;
}
function editSteps() {
    before = { active: active.value, custom: custom.value };
    draft.value = { steps: [...shown.value.steps], developers: [...shown.value.developers] };
}
function cancelEdit() {
    draft.value = null;
    active.value = before.active;
    custom.value = before.custom;
}
function change(next) {
    draft.value = { ...draft.value, ...next };
    if (!current.value?.saved) active.value = 'custom';
}
const withStep = (id) => (isSelected(id) ? shown.value.steps.filter((x) => x !== id) : allIds.value.filter((x) => isSelected(x) || x === id));
const toggleStep = (id) => change({ steps: withStep(id) });
// Agents under a step: ticking one turns the step on, unticking the last one turns it off.
const agentOn = (r, key) => r.selected && (!r.developer || key === 'devops' || shown.value.developers.includes(key));
function toggleAgent(r, key) {
    if (key === 'devops') return;
    if (!r.developer) return toggleStep(r.id);
    if (!r.selected) return change({ steps: withStep(r.id), developers: [key] });
    const left = DEVELOPERS.filter((k) => (k === key) !== shown.value.developers.includes(k));
    change(left.length ? { developers: left } : { steps: withStep(r.id), developers: [...DEVELOPERS] });
}

// Saved options: save the ticks under a name, change, rename or delete one you saved.
const optionName = ref('');
const renaming = ref(false);
const confirmDelete = ref(false);
const optionError = ref('');
const optionBusy = ref(false);
watch(active, () => {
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
        if (!name || !draft.value.steps.length) return;
        const key = await store.savePhasePreset(name, draft.value.steps, draft.value.developers);
        optionName.value = '';
        draft.value = null;
        custom.value = null;
        if (key) active.value = key;
    });
const updateSteps = () =>
    optionCall(async () => {
        if (!current.value?.id || !draft.value.steps.length) return;
        await store.updatePhasePresetSteps(current.value.id, draft.value.steps, draft.value.developers);
        draft.value = null;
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
        renaming.value = false;
        optionName.value = '';
    });
const deleteOption = () =>
    optionCall(async () => {
        if (!current.value?.id) return;
        await store.deletePhasePreset(current.value.id);
        active.value = 'full';
    });

// Every step of the shown type with the agents that can do it.
const rows = computed(() =>
    (preview.value?.steps ?? []).map((s) => {
        const developer = s.agent === 'developer';
        return {
            id: s.id,
            developer,
            selected: isSelected(s.id),
            // DevOps is not yours to tick: Ghost gives it the Docker, CI and deployment work of a build step (AgentPicker).
            agents: (developer ? [...DEVELOPERS, 'devops'] : [s.agent]).map((key) => ({ key, auto: developer && key === 'devops', name: store.agents.find((a) => a.key === key)?.name ?? AGENT_NAMES[key] ?? key })),
        };
    }),
);

async function loadPreview() {
    try {
        const asked = type.value;
        const data = await api.post('/preview', { type: asked, developers: shown.value.developers });
        if (asked === type.value) preview.value = data;
        error.value = '';
    } catch (e) {
        error.value = e.message;
    }
}
watch([type, () => shown.value.developers.join()], loadPreview);

onMounted(async () => {
    if (!store.engineList.length) await store.loadMeta();
    const [list, workflows, settings] = await Promise.all([
        api.get('/phase-presets').catch(() => null),
        api.get('/workflows').catch(() => []),
        api.get('/settings').catch(() => null),
    ]);
    if (list) store.phasePresets = list;
    workflowIds.value = workflows.flatMap((w) => w.steps.map((s) => s.id));
    gates.value = settings?.values?.gates ?? {};
    loadPreview();
    store.loadSkills().catch(() => {}); // shown in the process flow
});
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 16px">
        <PageHeader title="Tuning" sub="The phase options you pick from in chat, and the process each type of request goes through." />

        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap">
            <span id="type-label" class="lbl">Type of request</span>
            <div role="group" aria-labelledby="type-label" style="display: flex; gap: 4px; flex-wrap: wrap">
                <button v-for="[id, t] in TABS" :key="id" type="button" class="tab" :class="{ on: type === id }" :aria-pressed="type === id" :title="t.desc" @click="type = id">{{ t.name }}</button>
            </div>
        </div>

        <!-- Phases: the options, and the steps the highlighted one runs -->
        <section class="card" aria-label="Phases" style="padding: 18px; display: flex; flex-direction: column; gap: 12px">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap">
                <h2 class="lbl" style="margin: 0">Phases</h2>
                <span style="font-size: 12.5px; color: var(--muted)">{{ rows.filter((r) => r.selected).length }} of {{ rows.length }} steps</span>
            </div>
            <div role="group" aria-label="Phase options" style="display: flex; gap: 6px; flex-wrap: wrap">
                <button v-for="p in [...presets, { key: 'custom', label: 'Custom' }]" :key="p.key" type="button" class="pill" :class="{ on: active === p.key }" :aria-pressed="active === p.key" @click="pickPreset(p.key)">
                    <svg v-if="p.saved" width="11" height="11" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" style="flex: none"><path d="M6 3h12a1 1 0 0 1 1 1v17l-7-4-7 4V4a1 1 0 0 1 1-1z" /></svg>{{ p.label }}<span v-if="p.saved" class="sr-only"> (saved)</span>
                </button>
            </div>

            <div v-if="rows.length" style="display: flex; flex-direction: column; gap: 10px">
                <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 8px; align-items: stretch">
                    <fieldset v-for="r in rows" :key="r.id" class="step" :class="{ on: r.selected }">
                        <legend class="sr-only">{{ STEP_LABELS[r.id] ?? r.id }}</legend>
                        <span aria-hidden="true" style="font-size: 13px; font-weight: 600">{{ STEP_LABELS[r.id] ?? r.id }}</span>
                        <component :is="draft ? 'label' : 'div'" v-for="a in r.agents" :key="a.key" class="who" :class="{ off: !agentOn(r, a.key), edit: draft }">
                            <input v-if="draft" type="checkbox" :checked="agentOn(r, a.key)" :disabled="a.auto" style="width: 16px; height: 16px; padding: 0; flex: none" @change="toggleAgent(r, a.key)" />
                            <span class="dot" aria-hidden="true" :style="{ background: agentOn(r, a.key) ? phaseColor(a.key) : 'var(--border)' }" />{{ a.name }}<span v-if="!draft" class="sr-only">{{ agentOn(r, a.key) ? ' (runs)' : ' (does not run)' }}</span>
                            <span v-if="a.auto" class="auto" title="Ghost gives DevOps the Docker, CI and deployment work of this step, whoever you tick">(infra only)</span>
                        </component>
                    </fieldset>
                </div>
                <p v-if="draft" style="margin: 0; font-size: 12px; color: var(--muted)">Tick an agent to run its step. A step with no agent ticked does not run. With both developers on Implement, Ghost picks one per story; with one, that one builds everything. DevOps cannot be unticked: Docker, CI and deployment work always goes to it.</p>

                <!-- Editing: update the saved option, or save Custom under a name -->
                <div v-if="draft && current?.saved" class="opt" style="border-color: color-mix(in srgb, var(--accent) 45%, var(--border))">
                    <span style="font-size: 13px; flex: 1 1 220px">Changing <strong>“{{ current.label }}”</strong></span>
                    <button type="button" class="btn btn-p" style="min-height: 32px" :disabled="optionBusy || !draft.steps.length || !changed" @click="updateSteps">Update “{{ current.label }}”</button>
                    <button type="button" class="btn" style="min-height: 32px" :disabled="optionBusy" @click="cancelEdit">Cancel</button>
                </div>
                <div v-else-if="draft && active === 'custom'" class="opt">
                    <label for="option-name" style="font-size: 12px; color: var(--muted)">Save as an option for chat</label>
                    <input id="option-name" v-model="optionName" maxlength="60" placeholder="e.g. Backend only" style="flex: 1 1 180px; min-width: 0; height: 32px; padding: 0 10px" @keydown.enter.prevent="saveOption" />
                    <button type="button" class="btn btn-p" style="min-height: 32px" :disabled="optionBusy || !optionName.trim() || !draft.steps.length" @click="saveOption">Save</button>
                    <button type="button" class="btn" style="min-height: 32px" :disabled="optionBusy" @click="cancelEdit">Cancel</button>
                </div>
                <div v-else-if="draft" class="opt">
                    <span style="font-size: 12px; color: var(--muted); flex: 1 1 auto">Built-in options stay as they are: your first change moves to Custom.</span>
                    <button type="button" class="btn" style="min-height: 32px" @click="cancelEdit">Cancel</button>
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
                        <span style="font-size: 12px; color: var(--muted); flex: 1 1 auto">Your saved option. Pick it in chat when you send a request.</span>
                        <button type="button" class="btn" style="min-height: 30px; font-size: 12px" @click="editSteps">Edit steps</button>
                        <button type="button" class="btn" style="min-height: 30px; font-size: 12px" @click="startRename">Rename</button>
                        <button type="button" class="btn" style="min-height: 30px; font-size: 12px; color: var(--red)" @click="confirmDelete = true">Delete</button>
                    </template>
                </div>
                <div v-else class="opt">
                    <span style="font-size: 12px; color: var(--muted); flex: 1 1 auto">{{ active === 'custom' ? 'Choose your own steps, then save them under a name to use them in chat.' : active === 'full' ? 'Always runs every step. To choose your own steps, pick Custom.' : 'Built-in option. Pick it in chat when you send a request.' }}</span>
                    <button v-if="active !== 'full'" type="button" class="btn" style="min-height: 30px; font-size: 12px" @click="editSteps">Edit steps</button>
                </div>
                <p v-if="optionError" role="alert" style="margin: 0; color: var(--red); font-size: 12px">{{ optionError }}</p>
            </div>
            <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 12px">{{ error }}</p>
        </section>

        <ProcessFlow :type="type" :preview="preview" :selected="shown.steps" :gates="gates" :developers="shown.developers" :editable="!!draft" @toggle="toggleStep" />
    </main>
</template>

<style scoped>
.tab { font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; min-height: 30px; padding: 0 12px; border-radius: 999px; border: 1px solid var(--border); background: var(--panel2); color: var(--muted); white-space: nowrap; }
.tab.on { background: var(--accent); border-color: var(--accent); color: var(--accentText); }
.pill { font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; min-height: 32px; padding: 0 12px; border-radius: 999px; border: 1px solid var(--border); background: var(--panel2); color: var(--muted); display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
.pill.on { background: var(--accent); border-color: var(--accent); color: var(--accentText); }
.step { margin: 0; min-width: 0; display: flex; flex-direction: column; gap: 4px; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border); }
.step.on { border-color: color-mix(in srgb, var(--accent) 55%, var(--border)); background: color-mix(in srgb, var(--accent) 8%, var(--panel2)); }
.step:not(.on) { color: var(--muted); }
.who { display: flex; align-items: center; gap: 8px; min-height: 28px; font-size: 13px; }
.who.edit { cursor: pointer; }
.who.off:not(.edit) { color: var(--muted); opacity: 0.6; }
.opt { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; padding: 8px 10px; border-radius: 10px; background: var(--panel2); border: 1px solid transparent; }
.auto { align-self: center; margin-left: -4px; font-size: 11px; line-height: 1; color: var(--muted); white-space: nowrap; }
</style>
