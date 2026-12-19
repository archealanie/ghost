<script setup>
import { computed, ref } from 'vue';
import { api } from '../lib/api';
import { modelFor } from '../lib/agents';
import { useDashboardStore } from '../stores/dashboard';

// Edit an agent's name, role, engine, model and standing instructions.
const props = defineProps({ agent: { type: Object, required: true } });
const store = useDashboardStore();
const TIERS = ['deep', 'standard', 'fast'];
const CUSTOM = '__custom';
const emit = defineEmits(['close', 'saved']);

const name = ref(props.agent.name);
const role = ref(props.agent.role ?? '');
const instructions = ref(props.agent.instructions ?? '');
const busy = ref(false);
const error = ref('');
const confirmRestore = ref(false);

// Engine and model. Auto: the router picks both. Manual: you pin the engine, then a tier's model or an exact model id.
const pinned = ref(!!props.agent.pinned);
const engine = ref(props.agent.default_engine);
const choice = ref(props.agent.model ? CUSTOM : props.agent.tier);
const customModel = ref(props.agent.model ?? '');
const engines = computed(() => store.engineList);
const engineName = (key) => engines.value.find((e) => e.key === key)?.product ?? key;
const tierLabel = (t) => `${modelFor(engines.value, engine.value, t)} · ${t} tier`;
function changeEngine(v) {
    // A model id belongs to one vendor; a new engine starts from its tier's model.
    if (v !== engine.value && choice.value === CUSTOM) {
        choice.value = props.agent.tier;
        customModel.value = '';
    }
    engine.value = v;
}
const routing = computed(() =>
    pinned.value
        ? { default_engine: engine.value, tier: choice.value === CUSTOM ? props.agent.tier : choice.value, model: choice.value === CUSTOM ? customModel.value.trim() || null : null }
        : { default_engine: props.agent.auto_engine, tier: null, model: null },
);
const routingDirty = computed(() => {
    const a = props.agent;
    if (!pinned.value) return !!a.pinned;
    const r = routing.value;
    return !a.pinned || r.default_engine !== a.default_engine || r.tier !== a.tier || r.model !== (a.model ?? null);
});
const customMissing = computed(() => pinned.value && choice.value === CUSTOM && !customModel.value.trim());

const textDirty = computed(() => name.value !== props.agent.name || role.value !== (props.agent.role ?? '') || instructions.value !== (props.agent.instructions ?? ''));
const dirty = computed(() => textDirty.value || routingDirty.value);
const differsFromDefault = computed(() => {
    const d = props.agent.default;
    return !!d && (name.value !== d.name || role.value !== d.role || instructions.value.trim() !== d.instructions.trim());
});

async function run(fn) {
    busy.value = true;
    error.value = '';
    try {
        emit('saved', await fn());
        emit('close');
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}

const save = () => run(() => api.patch(`/agents/${props.agent.id}`, { name: name.value.trim(), role: role.value.trim() || null, instructions: instructions.value.trim(), ...(routingDirty.value ? routing.value : {}) }));

if (!store.engineList.length) store.loadMeta?.();

// Skills of the current project: ticking one saves at once (it lives in the project's .aiw/skills/).
if (store.projectId && store.skillsProject !== store.projectId) store.loadSkills(store.projectId).catch(() => {});
const projectSkills = computed(() => (store.skillsProject === store.projectId ? store.skills : []));
const skillBusy = ref('');
const skillError = ref('');
async function toggleSkill(skill, on) {
    skillBusy.value = skill.slug;
    skillError.value = '';
    try {
        await store.assignSkill(store.projectId, skill.slug, props.agent.key, on);
    } catch (e) {
        skillError.value = e.message;
    } finally {
        skillBusy.value = '';
    }
}

function restore() {
    if (!confirmRestore.value) {
        confirmRestore.value = true;
        return;
    }
    run(() => api.post(`/agents/${props.agent.id}/defaults`));
}
</script>

<template>
    <div role="dialog" aria-modal="true" :aria-label="`Edit ${agent.name}`" style="position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent)" @click.self="emit('close')">
        <form class="card" style="width: 100%; max-width: 760px; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45)" @submit.prevent="save">
            <header style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--border)">
                <div>
                    <div class="lbl">Edit agent · <span class="mono">{{ agent.key }}</span></div>
                    <h2 style="margin: 2px 0 0; font-size: 16px">{{ agent.name }}</h2>
                    <div style="font-size: 12px; color: var(--muted); margin-top: 4px">These instructions are the agent's standing brief. Ghost adds the step's task, the project memory and the files to read on every run.</div>
                </div>
                <button type="button" class="btn" aria-label="Close" style="min-height: 32px" @click="emit('close')">Close</button>
            </header>

            <div style="flex: 1 1 auto; min-height: 0; overflow: auto; padding: 16px 18px; display: flex; flex-direction: column; gap: 14px">
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px">
                    <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Name
                        <input v-model="name" required minlength="2" maxlength="60" />
                    </label>
                    <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Role (one line on the card)
                        <input v-model="role" maxlength="120" />
                    </label>
                </div>
                <fieldset style="margin: 0; padding: 12px 14px; border: 1px solid var(--border); border-radius: 10px; display: flex; flex-direction: column; gap: 10px">
                    <legend style="padding: 0 6px; font-size: 12px; color: var(--muted)">Engine and model</legend>
                    <div role="group" aria-label="Engine and model selection" style="display: inline-flex; align-self: flex-start; background: var(--panel2); border: 1px solid var(--border); border-radius: 8px; padding: 2px">
                        <button v-for="[v, l] in [[false, 'Auto'], [true, 'Manual']]" :key="l" type="button" :aria-pressed="pinned === v" :style="{ font: 'inherit', fontSize: '12px', fontWeight: 600, minHeight: '30px', padding: '0 14px', border: 0, borderRadius: '6px', cursor: 'pointer', background: pinned === v ? 'var(--accent)' : 'transparent', color: pinned === v ? 'var(--accentText)' : 'var(--muted)' }" @click="pinned = v">{{ l }}</button>
                    </div>
                    <p v-if="!pinned" style="margin: 0; font-size: 12px; color: var(--muted)">
                        The router picks: {{ engineName(agent.auto_engine) }}, {{ modelFor(engines, agent.auto_engine, agent.auto_tier) }} ({{ agent.auto_tier }} tier), one tier up for complex work or a retry, and another engine if this one is off or over budget.
                    </p>
                    <template v-else>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px">
                            <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Engine
                                <select :value="engine" @change="changeEngine($event.target.value)">
                                    <option v-for="e in engines" :key="e.key" :value="e.key" :disabled="!e.enabled && e.key !== engine">{{ e.product ?? e.label }}{{ e.enabled ? '' : ' (off)' }}</option>
                                </select>
                            </label>
                            <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Model
                                <select v-model="choice">
                                    <option v-for="t in TIERS" :key="t" :value="t">{{ tierLabel(t) }}</option>
                                    <option :value="CUSTOM">Exact model id…</option>
                                </select>
                            </label>
                        </div>
                        <label v-if="choice === CUSTOM" style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Model id, as the {{ engineName(engine) }} CLI takes it
                            <input v-model="customModel" class="mono" required maxlength="120" :placeholder="engine === 'claude' ? 'e.g. claude-opus-5-5' : engine === 'codex' ? 'e.g. gpt-5-codex' : 'model id'" />
                        </label>
                        <p style="margin: 0; font-size: 12px; color: var(--muted)">
                            {{ choice === CUSTOM ? 'Always this model, no tier bumps. If the engine is off or over budget, the fallback engine uses its own model for the tier.' : 'One tier up for complex work or a retry. If the engine is off or over budget, Ghost falls back to the next one.' }}
                        </p>
                    </template>
                </fieldset>
                <fieldset style="margin: 0; padding: 12px 14px; border: 1px solid var(--border); border-radius: 10px; display: flex; flex-direction: column; gap: 8px">
                    <legend style="padding: 0 6px; font-size: 12px; color: var(--muted)">Skills{{ store.project?.name ? ` in ${store.project.name}` : '' }}</legend>
                    <p v-if="!store.projectId" style="margin: 0; font-size: 12px; color: var(--muted)">Pick a project first: skills belong to a project.</p>
                    <template v-else>
                        <div v-if="projectSkills.length" style="display: flex; flex-direction: column; gap: 2px">
                            <label v-for="sk in projectSkills" :key="sk.slug" style="display: flex; gap: 10px; align-items: center; font-size: 13px; min-height: 30px; cursor: pointer" :style="{ opacity: sk.enabled ? 1 : 0.55 }">
                                <input type="checkbox" :checked="sk.agents.includes(agent.key)" :disabled="skillBusy === sk.slug" style="width: 16px; height: 16px; padding: 0; flex: none" @change="toggleSkill(sk, $event.target.checked)" />
                                <span style="min-width: 0"><strong>{{ sk.name }}</strong><span v-if="!sk.enabled" style="color: var(--muted)"> · off</span></span>
                            </label>
                        </div>
                        <p v-else style="margin: 0; font-size: 12px; color: var(--muted)">No skills in this project yet.</p>
                        <p v-if="skillError" role="alert" style="margin: 0; color: var(--red); font-size: 12px">{{ skillError }}</p>
                        <span style="font-size: 12px; color: var(--muted)">Ticks save at once. <RouterLink to="/tuning" @click="emit('close')">Write or edit skills in Tuning</RouterLink></span>
                    </template>
                </fieldset>
                <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">
                    <span style="display: flex; justify-content: space-between"><span>Instructions</span><span class="mono">{{ instructions.length }} / 20000</span></span>
                    <textarea v-model="instructions" class="mono" rows="16" required minlength="10" maxlength="20000" style="font-size: 12.5px; line-height: 1.55; resize: vertical" />
                </label>
                <p v-if="['reviewer', 'qa', 'security'].includes(agent.key)" style="margin: 0; font-size: 12px; color: var(--muted)">
                    Keep the last-line verdict (<span class="mono">{{ agent.key === 'qa' ? 'TESTS: PASS / FAIL' : agent.key === 'security' ? 'SECURITY: PASS / FAIL' : 'VERDICT: PASS / CHANGES' }}</span>): Ghost reads it to decide whether to loop back to the developer.
                </p>
                <details v-if="agent.default && differsFromDefault">
                    <summary style="cursor: pointer; font-size: 12px; color: var(--muted)">Ghost's default instructions</summary>
                    <pre class="mono" style="margin: 8px 0 0; padding: 10px 12px; border-radius: 8px; background: var(--code); font-size: 12px; white-space: pre-wrap; max-height: 240px; overflow: auto">{{ agent.default.instructions }}</pre>
                </details>
            </div>

            <footer style="display: flex; gap: 8px; align-items: center; justify-content: space-between; flex-wrap: wrap; padding: 14px 18px; border-top: 1px solid var(--border)">
                <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap">
                    <button v-if="agent.default && agent.customized" class="btn" type="button" :disabled="busy" @click="restore">{{ confirmRestore ? 'Click again to restore' : 'Restore defaults' }}</button>
                    <span v-if="confirmRestore" style="font-size: 12px; color: var(--muted)">Name, role and instructions go back to Ghost's. Engine and model stay.</span>
                </div>
                <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
                <div style="display: flex; gap: 8px">
                    <button class="btn" type="button" :disabled="busy" @click="emit('close')">Cancel</button>
                    <button class="btn btn-p" type="submit" :disabled="busy || !dirty || customMissing">Save</button>
                </div>
            </footer>
        </form>
    </div>
</template>
