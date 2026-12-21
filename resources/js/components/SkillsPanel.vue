<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useDashboardStore } from '../stores/dashboard';
import { AGENT_NAMES, PHASES, phaseColor } from '../lib/agents';

/**
 * The Skills tab of the Agents page: every skill, the same for every project: create, edit, turn on or off,
 * delete, and pick the agents that use each one (the agent itself reads a skill only when a step
 * needs it). Every change saves at once.
 */
const store = useDashboardStore();
const route = useRoute();
const router = useRouter();

const error = ref('');
const busy = ref(false);
const editing = ref(null); // null, 'new', or a skill's slug
const form = reactive({ name: '', agents: [], body: '' });
// The skill's folder name: lowercase letters, numbers and hyphens (as the server makes it).
const slugOf = (name) =>
    name
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 56);
const slugPreview = computed(() => (editing.value && editing.value !== 'new' ? editing.value : slugOf(form.name)));
const confirmDelete = ref(null);

// Every agent in phase order, then any the phases do not list.
const agentOptions = computed(() => {
    const known = PHASES.flatMap((p) => p.keys);
    const keys = [...known, ...store.agents.map((a) => a.key).filter((k) => !known.includes(k))];
    return keys.map((key) => ({ key, name: store.agents.find((a) => a.key === key)?.name ?? AGENT_NAMES[key] ?? key }));
});
const agentName = (key) => agentOptions.value.find((a) => a.key === key)?.name ?? key;

const loaded = ref(false);
onMounted(async () => {
    await store.loadSkills().catch((e) => (error.value = e.message));
    loaded.value = true;
    fromLink();
});
const list = computed(() => store.skills);

async function call(fn) {
    busy.value = true;
    error.value = '';
    try {
        await fn();
        return true;
    } catch (e) {
        error.value = e.message;
        return false;
    } finally {
        busy.value = false;
    }
}

function open(skill = null) {
    editing.value = skill?.slug ?? 'new';
    Object.assign(form, {
        name: skill?.name ?? '',
        agents: [...(skill?.agents ?? [])],
        body: skill?.body ?? '',
    });
    error.value = '';
}
const close = () => {
    editing.value = null;
    if (route.query.skill || route.query.for) router.replace({ path: '/agents', query: { tab: 'skills' } });
};
// Links from an agent's card: ?skill=<slug> opens that skill, ?for=<agent> starts a new one for the agent.
function fromLink() {
    const { skill, for: agent } = route.query;
    if (agent) open({ agents: [agent] });
    else if (skill) {
        const found = list.value.find((s) => s.slug === skill);
        if (found) open(found);
    }
}
watch(() => [route.query.skill, route.query.for], () => loaded.value && fromLink());
async function save() {
    const slug = editing.value === 'new' ? null : editing.value;
    // keywords/types: [] clear filters from older skills, which the form no longer shows.
    const data = { name: form.name.trim(), agents: form.agents, keywords: [], types: [], body: form.body };
    if (await call(() => store.saveSkill(data, slug))) close();
}
const toggle = (s) => call(() => store.saveSkill({ enabled: !s.enabled }, s.slug));
async function remove(s) {
    if (confirmDelete.value !== s.slug) return (confirmDelete.value = s.slug);
    if (await call(() => store.deleteSkill(s.slug))) confirmDelete.value = null;
}
</script>

<template>
    <section class="card" aria-labelledby="skills-h" style="padding: 18px; display: flex; flex-direction: column; gap: 12px">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap">
            <div>
                <h2 id="skills-h" class="lbl" style="margin: 0">Skills</h2>
                <div style="font-size: 12px; color: var(--muted); margin-top: 4px">Know-how you give to agents, used in every project. An agent reads a skill only when its step needs it.</div>
            </div>
            <button v-if="editing !== 'new'" type="button" class="btn" style="min-height: 32px" @click="open()">New skill</button>
        </div>

        <!-- Create or edit -->
        <form v-if="editing" class="skill-form" @submit.prevent="save">
            <label class="fld">Name (one line)
                <input v-model="form.name" required minlength="2" maxlength="64" placeholder="laravel-conventions" />
                <span style="font-size: 11.5px">
                    <template v-if="slugPreview">Saved as <span class="mono">{{ slugPreview }}</span>{{ editing !== 'new' ? ' (stays when you rename)' : '' }}</template>
                    <template v-else>Lowercase letters, numbers and hyphens; spaces become hyphens</template>
                </span>
            </label>
            <fieldset style="margin: 0; padding: 0; border: 0; display: flex; flex-direction: column; gap: 6px">
                <legend class="fld" style="margin-bottom: 6px">Agents that use it{{ form.agents.length > 1 ? ' (a change here reaches all of them)' : '' }}</legend>
                <div style="display: flex; gap: 6px; flex-wrap: wrap">
                    <label v-for="a in agentOptions" :key="a.key" class="chk" :class="{ on: form.agents.includes(a.key) }">
                        <input v-model="form.agents" type="checkbox" :value="a.key" class="sr-only" />
                        <span class="dot" aria-hidden="true" :style="{ background: phaseColor(a.key) }" />{{ a.name }}
                    </label>
                </div>
            </fieldset>
            <label class="fld">Skill (Markdown: rules, steps, examples)
                <textarea v-model="form.body" class="mono" rows="10" maxlength="60000" style="font-size: 12.5px; line-height: 1.55; resize: vertical" placeholder="# Rules&#10;- Controllers stay thin: validation in Form Requests&#10;- ..." />
            </label>
            <div style="display: flex; gap: 8px; justify-content: flex-end; align-items: center; flex-wrap: wrap">
                <button type="button" class="btn" style="min-height: 32px" :disabled="busy" @click="close">Cancel</button>
                <button type="submit" class="btn btn-p" style="min-height: 32px" :disabled="busy || form.name.trim().length < 2">{{ busy ? 'Saving…' : editing === 'new' ? 'Create skill' : 'Save skill' }}</button>
            </div>
        </form>

        <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 12px">{{ error }}</p>

        <p v-if="loaded && !error && !list.length && !editing" style="margin: 0; font-size: 13px; color: var(--muted)">No skills yet.</p>
        <ul v-if="list.length" style="list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px">
            <li v-for="s in list" v-show="editing !== s.slug" :key="s.slug" class="skill" :class="{ off: !s.enabled }">
                <button type="button" role="switch" :aria-checked="s.enabled" :aria-label="`${s.name} ${s.enabled ? 'on' : 'off'}`" class="switch" :class="{ on: s.enabled }" :disabled="busy" @click="toggle(s)"><span aria-hidden="true" /></button>
                <div style="flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; gap: 4px">
                    <div style="font-size: 13px; font-weight: 600">{{ s.name }}</div>
                    <div style="display: flex; gap: 4px; flex-wrap: wrap; font-size: 11.5px">
                        <span v-for="k in s.agents" :key="k" class="tag"><span class="dot" aria-hidden="true" :style="{ background: phaseColor(k) }" />{{ agentName(k) }}</span>
                        <span v-if="!s.agents.length" style="color: var(--amber)">No agent uses it yet</span>
                    </div>
                </div>
                <template v-if="confirmDelete === s.slug">
                    <button type="button" class="btn" style="min-height: 30px; font-size: 12px; color: var(--red); border-color: var(--red)" :disabled="busy" @click="remove(s)">Delete</button>
                    <button type="button" class="btn" style="min-height: 30px; font-size: 12px" @click="confirmDelete = null">Cancel</button>
                </template>
                <template v-else>
                    <button type="button" class="btn" style="min-height: 30px; font-size: 12px" @click="open(s)">Edit</button>
                    <button type="button" class="btn" style="min-height: 30px; font-size: 12px; color: var(--red)" :aria-label="`Delete ${s.name}`" @click="remove(s)">Delete</button>
                </template>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.skill-form { display: flex; flex-direction: column; gap: 12px; padding: 12px; border-radius: 10px; background: var(--panel2); border: 1px solid color-mix(in srgb, var(--accent) 40%, var(--border)); }
.fld { display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted); }
.chk { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; min-height: 28px; padding: 0 10px; border-radius: 999px; border: 1px solid var(--border); color: var(--muted); cursor: pointer; }
.chk.on { color: var(--text); border-color: color-mix(in srgb, var(--accent) 60%, var(--border)); background: color-mix(in srgb, var(--accent) 12%, transparent); }
.chk:focus-within { outline: 2px solid var(--accent); outline-offset: 2px; }
.skill { display: flex; align-items: center; gap: 10px; padding: 9px 10px; border-radius: 10px; border: 1px solid var(--border); }
.skill.off > div { opacity: 0.55; }
.tag { display: inline-flex; align-items: center; gap: 5px; padding: 1px 8px; border-radius: 999px; background: var(--panel2); }
.switch { flex: none; width: 34px; height: 20px; border-radius: 999px; border: 0; padding: 2px; cursor: pointer; background: var(--border); display: flex; justify-content: flex-start; }
.switch.on { background: var(--accent); justify-content: flex-end; }
.switch span { width: 16px; height: 16px; border-radius: 50%; background: #fff; }
</style>
