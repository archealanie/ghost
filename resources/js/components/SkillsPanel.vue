<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useDashboardStore } from '../stores/dashboard';
import { AGENT_NAMES, PHASES, phaseColor } from '../lib/agents';
import { api } from '../lib/api';

/**
 * A project's skills on the Tuning page: create, edit, turn on or off, delete, pick the agents that
 * use each one (the agent itself reads a skill only when a step needs it). Every change saves at once to
 * .aiw/skills/<slug>/SKILL.md. Also: the shared library, and the CLIs' own skills in the project.
 */
const props = defineProps({ projectId: { type: Number, default: null } });
const store = useDashboardStore();

const error = ref('');
const busy = ref(false);
const editing = ref(null); // null, 'new', or a skill's slug
const form = reactive({ name: '', agents: [], body: '' });
// The skill's folder and CLI skill name: lowercase letters, numbers and hyphens (as the server makes it).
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

watch(
    () => props.projectId,
    async (pid) => {
        editing.value = null;
        error.value = '';
        if (pid) await store.loadSkills(pid).catch((e) => (error.value = e.message));
        if (pid) loadCli();
    },
    { immediate: true },
);
const list = computed(() => (store.skillsProject === props.projectId ? store.skills : []));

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
    showLibrary.value = false;
}
async function save() {
    const slug = editing.value === 'new' ? null : editing.value;
    // keywords/types: [] clear filters from older skills, which the form no longer shows.
    const data = { name: form.name.trim(), agents: form.agents, keywords: [], types: [], body: form.body };
    if (await call(() => store.saveSkill(props.projectId, data, slug))) editing.value = null;
}
const toggle = (s) => call(() => store.saveSkill(props.projectId, { enabled: !s.enabled }, s.slug));
// The shared library: skills to reuse in any project.
const showLibrary = ref(false);
const library = ref([]);
const notice = ref('');
function say(text) {
    notice.value = text;
    setTimeout(() => notice.value === text && (notice.value = ''), 2500);
}
async function openLibrary() {
    showLibrary.value = !showLibrary.value;
    if (showLibrary.value) await call(async () => (library.value = await api.get('/skill-library')));
}
const inProject = (slug) => list.value.some((x) => x.slug === slug);
const addFromLibrary = (s) =>
    call(async () => {
        await api.post(`/projects/${props.projectId}/skills-library/${s.slug}`);
        await store.loadSkills(props.projectId);
        say(`Added “${s.name}” to this project.`);
    });
const forgetLibrary = (s) =>
    call(async () => {
        await api.delete(`/skill-library/${s.slug}`);
        library.value = library.value.filter((x) => x.slug !== s.slug);
    });
const share = (s) =>
    call(async () => {
        await api.post(`/projects/${props.projectId}/skills/${s.slug}/share`);
        say(`“${s.name}” is in the library now.`);
        if (showLibrary.value) library.value = await api.get('/skill-library');
    });

// The CLIs' own skills in the project, which Claude Code and Codex load themselves when one fits.
const cli = ref([]);
async function loadCli() {
    cli.value = await api.get(`/projects/${props.projectId}/cli-skills`).catch(() => []);
}
const exportCli = (slug) =>
    call(async () => {
        cli.value = await api.post(`/projects/${props.projectId}/skills/${slug}/export`);
        say('Copied to .claude/skills/ and .agents/skills/.');
    });
const CLI_NAMES = { claude: 'Claude Code', codex: 'Codex' };

async function remove(s) {
    if (confirmDelete.value !== s.slug) return (confirmDelete.value = s.slug);
    if (await call(() => store.deleteSkill(props.projectId, s.slug))) confirmDelete.value = null;
}
</script>

<template>
    <section class="card" aria-labelledby="skills-h" style="padding: 18px; display: flex; flex-direction: column; gap: 12px">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap">
            <div>
                <h2 id="skills-h" class="lbl" style="margin: 0">Skills</h2>
                <div style="font-size: 12px; color: var(--muted); margin-top: 4px">Know-how an agent reads when a step needs it. Saved at once in <span class="mono">.aiw/skills/</span>, so it travels with the project and works on every engine.</div>
            </div>
            <span style="display: flex; gap: 6px">
                <button type="button" class="btn" style="min-height: 32px" :aria-expanded="showLibrary" :disabled="!projectId" @click="openLibrary">Library</button>
                <button v-if="editing !== 'new'" type="button" class="btn" style="min-height: 32px" :disabled="!projectId" @click="open()">New skill</button>
            </span>
        </div>

        <!-- The shared library -->
        <div v-if="showLibrary" class="lib">
            <div style="font-size: 12px; color: var(--muted)">Shared library: skills you can add to any project. Share one from its row below.</div>
            <p v-if="!library.length" style="margin: 0; font-size: 13px; color: var(--muted)">The library is empty.</p>
            <div v-for="s in library" :key="s.slug" style="display: flex; align-items: center; gap: 8px; font-size: 13px">
                <span style="flex: 1 1 auto; min-width: 0"><strong>{{ s.name }}</strong></span>
                <button type="button" class="btn" style="min-height: 28px; font-size: 12px" :disabled="busy" @click="addFromLibrary(s)">{{ inProject(s.slug) ? 'Replace here' : 'Add' }}</button>
                <button type="button" class="btn" style="min-height: 28px; font-size: 12px; color: var(--red)" :disabled="busy" :aria-label="`Remove ${s.name} from the library`" @click="forgetLibrary(s)">Remove</button>
            </div>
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
                <legend class="fld" style="margin-bottom: 6px">Agents that use it</legend>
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
                <button v-if="editing !== 'new'" type="button" class="linkbtn" style="margin-right: auto" :disabled="busy" title="Write it to .claude/skills/ and .agents/skills/ so Claude Code and Codex can load it themselves" @click="exportCli(editing)">Copy to CLI skills</button>
                <button type="button" class="btn" style="min-height: 32px" :disabled="busy" @click="editing = null">Cancel</button>
                <button type="submit" class="btn btn-p" style="min-height: 32px" :disabled="busy || form.name.trim().length < 2">{{ busy ? 'Saving…' : editing === 'new' ? 'Create skill' : 'Save skill' }}</button>
            </div>
        </form>

        <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 12px">{{ error }}</p>
        <p v-else-if="notice" role="status" style="margin: 0; color: var(--green); font-size: 12px">{{ notice }}</p>

        <p v-if="!list.length && !editing" style="margin: 0; font-size: 13px; color: var(--muted)">No skills in this project yet.</p>
        <ul v-else style="list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px">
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
                    <button type="button" class="btn" style="min-height: 30px; font-size: 12px" :disabled="busy" title="Copy to the shared library" :aria-label="`Share ${s.name} to the library`" @click="share(s)">Share</button>
                    <button type="button" class="btn" style="min-height: 30px; font-size: 12px; color: var(--red)" :aria-label="`Delete ${s.name}`" @click="remove(s)">Delete</button>
                </template>
            </li>
        </ul>

        <!-- The CLIs' own skills -->
        <div style="display: flex; flex-direction: column; gap: 6px; border-top: 1px solid var(--border); padding-top: 12px">
            <div class="lbl">CLI skills in this project</div>
            <div style="font-size: 12px; color: var(--muted)">Claude Code (<span class="mono">.claude/skills/</span>) and Codex (<span class="mono">.agents/skills/</span>) load these themselves, only when one fits the step.</div>
            <p v-if="!cli.length" style="margin: 0; font-size: 13px; color: var(--muted)">None found.</p>
            <div v-for="c in cli" :key="c.path" style="display: flex; align-items: baseline; gap: 8px; font-size: 13px">
                <span class="tag" style="flex: none">{{ CLI_NAMES[c.cli] ?? c.cli }}</span>
                <span style="min-width: 0"><strong>{{ c.name }}</strong><span v-if="c.description" style="color: var(--muted)"> · {{ c.description }}</span></span>
            </div>
        </div>
    </section>
</template>

<style scoped>
.lib { display: flex; flex-direction: column; gap: 8px; padding: 12px; border-radius: 10px; background: var(--panel2); }
.linkbtn { font: inherit; font-size: 12.5px; font-weight: 600; color: var(--accent); background: none; border: 0; padding: 4px 0; cursor: pointer; }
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
