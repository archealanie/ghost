<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import PageHeader from '../components/PageHeader.vue';
import AgentEditor from '../components/AgentEditor.vue';
import SkillsPanel from '../components/SkillsPanel.vue';
import { useDashboardStore } from '../stores/dashboard';
import { useOrgState } from '../composables/useOrgState';
import { ENGINE_LABELS, PHASES, STEP_LABELS, modelFor, phaseColor, runtimeFor } from '../lib/agents';
import { api } from '../lib/api';
import { ago, tokens } from '../lib/format';

const store = useDashboardStore();
const org = useOrgState(store);
const route = useRoute();
const router = useRouter();
// ?tab=skills shows every skill; &skill=<slug> opens one, &for=<agent> starts a new one for that agent.
const tab = computed(() => (route.query.tab === 'skills' ? 'skills' : 'agents'));
const list = ref([]);
const error = ref('');
const TIERS = ['deep', 'standard', 'fast'];
const workflows = ref([]);
const editing = ref(null); // the agent open in the editor

// What each agent does: every workflow step it runs, from the workflow definitions.
// "developer" steps are run by Backend Dev or Frontend Dev; by a specialist when the work is only theirs (AgentPicker).
const SPECIALISTS = { devops: 'the request is about Docker, CI or deployment', qa: 'the request only asks for tests', writer: 'the request only asks for documentation' };
const WHEN = { security_sensitive: 'the change touches auth, input, uploads or queries', story_security: 'the story is marked Security: yes' };
const WORKFLOW_ORDER = ['new_project', 'feature', 'adjustment', 'bugfix', 'question', 'setup', 'onboarding'];
const duties = computed(() => {
    const out = {};
    const sorted = [...workflows.value].sort((a, b) => (WORKFLOW_ORDER.indexOf(a.key) + 99) % 99 - (WORKFLOW_ORDER.indexOf(b.key) + 99) % 99);
    for (const wf of sorted) {
        for (const s of wf.steps) {
            const keys = s.agent === 'developer' ? ['backend', 'frontend', ...Object.keys(SPECIALISTS)] : [s.agent];
            for (const k of keys) {
                (out[k] ??= []).push({
                    id: `${wf.key}-${s.id}`,
                    workflow: wf.name,
                    step: STEP_LABELS[s.id] ?? s.id,
                    task: s.task,
                    writes: s.writes,
                    edits: s.mode === 'edit',
                    perStory: s.per_story,
                    gate: s.gate,
                    when: s.agent === 'developer' && SPECIALISTS[k] ? SPECIALISTS[k] : s.when ? (WHEN[s.when] ?? s.when) : null,
                });
            }
        }
    }
    return out;
});

const RULES = {
    pm: 'Standard tier; bumped to deep for high-complexity requests.',
    ba: 'Standard tier for stories and acceptance criteria.',
    architect: 'Always the deep tier: design decisions with trade-offs.',
    backend: 'Standard tier; escalates one tier after a failed attempt.',
    frontend: 'Standard tier; escalates one tier after a failed attempt.',
    devops: 'Standard tier for config, Docker and shell work.',
    reviewer: 'Standard tier; deep for high complexity, security-sensitive work or a second failed round. Never the same vendor that wrote the code.',
    qa: 'Standard tier, runs the suite and writes missing tests.',
    security: 'Deep tier; runs only when the work touches auth, input, uploads or queries.',
    writer: 'Fast tier: docs and changelogs are cheap-model work.',
};

const agents = computed(() =>
    list.value.map((a) => {
        const st = org.status.value[a.key] ?? 'idle';
        const last = store.activity.find((r) => r.agent_key === a.key);
        const map = { working: ['Working', '--info'], done: ['Done', '--green'], failed: ['Failed', '--red'], 'waiting on you': ['Needs you', '--amber'], idle: ['Idle', '--muted'] };
        const [label, v] = map[st] ?? map.idle;
        const engine = a.default_engine;
        const tier = a.tier;
        return {
            ...a,
            initials: a.name.split(' ').map((w) => w[0]).join('').slice(0, 2).toUpperCase(),
            sLabel: label,
            sColor: `var(${v})`,
            sBg: `color-mix(in srgb, var(${v}) 15%, transparent)`,
            // What it really ran on last time (the CLI reports the full model id), in this project.
            lastRun: last?.engine ? { engine: ENGINE_LABELS[last.engine] ?? last.engine, model: last.model || null, ago: last.started_at ?? last.created_at ?? null } : null,
            rt: a.model ? { ...runtimeFor(store.engineList, engine, tier), model: a.model, effort: null } : runtimeFor(store.engineList, engine, tier),
            rule: RULES[a.key] ?? 'Router decides.',
            duties: duties.value[a.key] ?? [],
            steps: [...new Set((duties.value[a.key] ?? []).map((d) => d.step))],
            workflowCount: new Set((duties.value[a.key] ?? []).map((d) => d.workflow)).size,
            color: phaseColor(a.key),
        };
    }),
);

async function save(agent, patch) {
    error.value = '';
    try {
        const updated = await api.patch(`/agents/${agent.id}`, patch);
        list.value = list.value.map((a) => (a.id === agent.id ? { ...a, ...updated } : a));
    } catch (e) {
        error.value = e.message;
    }
}
const setAuto = (a) => save(a, { default_engine: a.auto_engine, tier: null, model: null });
const setManual = (a) => save(a, { tier: a.tier });
const allAuto = () => Promise.all(list.value.filter((a) => a.pinned).map(setAuto));

// The cards grouped by phase, in the order work flows.
const PHASE_LABELS = { PLAN: ['Plan', 'Scope, requirements and design'], BUILD: ['Build', 'Code, UI and environment'], VERIFY: ['Verify', 'Review, tests and security'], SHIP: ['Ship', 'Docs and handoff'] };
const groups = computed(() =>
    PHASES.map((p) => ({ key: p.name, label: PHASE_LABELS[p.name]?.[0] ?? p.name, sub: PHASE_LABELS[p.name]?.[1] ?? '', color: p.color, agents: agents.value.filter((a) => p.keys.includes(a.key)) })).filter((g) => g.agents.length),
);
const segBtn = (on) => ({ font: 'inherit', fontSize: '11.5px', fontWeight: 600, minHeight: '26px', padding: '0 10px', border: 0, borderRadius: '6px', cursor: 'pointer', background: on ? 'var(--accent)' : 'transparent', color: on ? 'var(--accentText)' : 'var(--muted)' });

function onSaved(updated) {
    list.value = list.value.map((a) => (a.id === updated.id ? { ...a, ...updated } : a));
}

async function toggle(a) {
    await save(a, { enabled: !a.enabled });
}


onMounted(async () => {
    if (!store.project && store.projectId) store.load();
    list.value = await api.get('/agents');
    workflows.value = await api.get('/workflows').catch(() => []);
    store.loadMeta();
    store.loadSkills().catch(() => {});
});
// The skills each agent uses, in every project.
const skillsOf = (key) => store.skills.filter((x) => x.agents.includes(key));
const otherSkills = (key) => store.skills.filter((x) => !x.agents.includes(key));
const adding = ref(null); // the agent whose "Add skill" choices are open
function addSkill(key) {
    if (!otherSkills(key).length) return router.push({ path: '/agents', query: { tab: 'skills', for: key } });
    adding.value = adding.value === key ? null : key;
}
async function give(key, slug) {
    error.value = '';
    try {
        await store.assignSkill(slug, key, true);
        adding.value = null;
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 22px">
        <PageHeader title="Agents" sub="Ten roles in four phases, each with its engine, model and skills.">
            <template v-if="tab === 'agents'" #actions>
                <button class="btn" type="button" @click="allAuto">Set all to Auto</button>
                <RouterLink class="btn" to="/engines">Engines and sign-in</RouterLink>
            </template>
        </PageHeader>

        <nav aria-label="Agents and skills" class="tabs">
            <RouterLink to="/agents" :class="{ on: tab === 'agents' }" :aria-current="tab === 'agents' ? 'page' : undefined">Agents</RouterLink>
            <RouterLink :to="{ path: '/agents', query: { tab: 'skills' } }" :class="{ on: tab === 'skills' }" :aria-current="tab === 'skills' ? 'page' : undefined">Skills<span v-if="store.skills.length" class="n">{{ store.skills.length }}</span></RouterLink>
        </nav>

        <SkillsPanel v-if="tab === 'skills'" />

        <template v-else>
            <details class="card" style="padding: 12px 16px">
                <summary style="cursor: pointer; font-size: 13px; font-weight: 600">How Auto picks engine and model</summary>
                <ul style="margin: 10px 0 4px; padding-left: 18px; font-size: 13px; display: flex; flex-direction: column; gap: 4px; color: var(--muted)">
                    <li>Architecture and security: the deep tier (strongest reasoning model). Review: standard, deep for high complexity, security-sensitive work or a second failed round.</li>
                    <li>Code edits: standard tier. Escalate one tier after a failed attempt or on COMPLEXITY: high.</li>
                    <li>The reviewer runs on another vendor than the developer, for a second opinion.</li>
                    <li>Docs and summaries: fast tier. A rate-limited or over-budget engine falls back to the next (Claude, Codex, Gemini).</li>
                    <li>Per project: pin agents in <span class="mono">.aiw/config.yaml</span>; per story: <span class="mono">engine:</span> / <span class="mono">tier:</span> lines in the story. <RouterLink to="/settings">Edit rules</RouterLink></li>
                </ul>
            </details>
            <p v-if="error" role="alert" style="margin: 0; color: var(--red)">{{ error }}</p>

            <section v-for="g in groups" :key="g.key" :aria-label="`${g.label} agents`" style="display: flex; flex-direction: column; gap: 10px">
                <h2 style="margin: 0; display: flex; align-items: baseline; gap: 10px; font-size: 13px">
                    <span :style="{ color: g.color, fontWeight: 700, letterSpacing: '.06em', textTransform: 'uppercase', display: 'inline-flex', alignItems: 'center', gap: '6px' }"><span class="dot" aria-hidden="true" :style="{ background: g.color }" />{{ g.label }}</span>
                    <span style="font-weight: 400; color: var(--muted); font-size: 12px">{{ g.sub }}</span>
                </h2>
                <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 12px">
                    <article v-for="a in g.agents" :key="a.id" class="card" :style="{ padding: '14px', display: 'flex', flexDirection: 'column', gap: '10px', opacity: a.enabled ? 1 : 0.55 }">
                        <!-- Who: name, role, status, edit, on/off. -->
                        <header style="display: flex; gap: 10px; align-items: center">
                            <span aria-hidden="true" :style="{ width: '36px', height: '36px', borderRadius: '10px', flex: 'none', display: 'grid', placeItems: 'center', fontWeight: 700, fontSize: '12.5px', background: `color-mix(in srgb, ${a.color} 18%, transparent)`, color: a.color }">{{ a.initials }}</span>
                            <div style="flex: 1 1 auto; min-width: 0">
                                <h3 style="margin: 0; font-size: 14.5px; font-weight: 600; display: flex; align-items: center; gap: 6px; flex-wrap: wrap">
                                    {{ a.name }}<span v-if="a.customized" class="chip" style="font-size: 10.5px; padding: 0 7px; font-weight: 600; color: var(--amber)" title="Name, role or instructions changed by you">edited</span>
                                    <span class="chip" :style="{ fontSize: '10.5px', padding: '0 7px', color: a.sColor, background: a.sBg, borderColor: 'transparent', fontWeight: 600 }"><span class="dot" :style="{ background: a.sColor }" />{{ a.sLabel }}</span>
                                </h3>
                                <div style="font-size: 12px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis" :title="a.role">{{ a.role }}</div>
                            </div>
                        </header>

                        <!-- Engine and model: what it is set to, and what it really ran on last time. -->
                        <div style="background: var(--panel2); border-radius: 10px; padding: 9px 10px; display: flex; flex-direction: column; gap: 7px">
                            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px">
                                <span class="lbl" style="margin: 0">{{ a.pinned ? 'Pinned by you' : 'Picked by the router' }}</span>
                                <div role="group" :aria-label="`Engine and model for ${a.name}`" style="flex: none; display: inline-flex; background: var(--panel); border: 1px solid var(--border); border-radius: 8px; padding: 2px">
                                    <button type="button" :aria-pressed="!a.pinned" :style="segBtn(!a.pinned)" @click="setAuto(a)">Auto</button>
                                    <button type="button" :aria-pressed="a.pinned" :style="segBtn(a.pinned)" @click="setManual(a)">Manual</button>
                                </div>
                            </div>
                            <dl style="margin: 0; display: grid; grid-template-columns: 58px minmax(0, 1fr); gap: 5px 10px; font-size: 12.5px; align-items: baseline">
                                <dt style="color: var(--muted)">Engine</dt>
                                <dd style="margin: 0; display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 6px">
                                    <span style="font-weight: 600">{{ a.rt.product }}</span>
                                    <span v-if="a.rt.version" class="mono" style="font-size: 11px; color: var(--muted)">v{{ a.rt.version }}</span>
                                    <template v-if="a.rt.access">
                                        <span class="dot" :style="{ background: a.rt.accessColor, alignSelf: 'center' }" />
                                        <RouterLink v-if="a.rt.accessColor === 'var(--amber)'" to="/engines" :style="{ color: a.rt.accessColor, fontSize: '11.5px' }">{{ a.rt.access }} · sign in</RouterLink>
                                        <span v-else :style="{ color: a.rt.accessColor, fontSize: '11.5px' }">{{ a.rt.access }}</span>
                                    </template>
                                </dd>
                                <dt style="color: var(--muted)">Model</dt>
                                <dd style="margin: 0; display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 6px">
                                    <span class="mono" style="font-weight: 600; overflow-wrap: anywhere">{{ a.rt.model }}</span>
                                    <span style="font-size: 11.5px; color: var(--muted)">{{ a.model ? 'exact id' : `${a.tier} tier` }}{{ a.rt.effort ? ` · ${a.rt.effort} effort` : '' }}</span>
                                </dd>
                                <dt style="color: var(--muted)">Last run</dt>
                                <dd style="margin: 0; font-size: 12px">
                                    <template v-if="a.lastRun"><span style="font-weight: 600">{{ a.lastRun.engine }}</span> · <span class="mono">{{ a.lastRun.model ?? 'model not reported' }}</span></template>
                                    <span v-else style="color: var(--muted)">no runs in this project yet</span>
                                </dd>
                            </dl>
                            <div v-if="!a.pinned" style="font-size: 11.5px; color: var(--muted); line-height: 1.45">Auto: {{ a.rule }}</div>
                            <div v-else style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px">
                                <select :aria-label="`Engine for ${a.name}`" :value="a.default_engine" style="min-height: 30px; font-size: 12.5px" @change="save(a, { default_engine: $event.target.value, tier: a.tier, model: null })">
                                    <option v-for="e in store.engineList" :key="e.key" :value="e.key" :disabled="!e.enabled">{{ e.product ?? e.label }}{{ e.enabled ? '' : ' (off)' }}</option>
                                </select>
                                <select :aria-label="`Model for ${a.name}`" :value="a.model ? '__custom' : a.tier" style="min-height: 30px; font-size: 12.5px" @change="save(a, { tier: $event.target.value, model: null })">
                                    <option v-if="a.model" value="__custom" disabled>{{ a.model }} (exact id)</option>
                                    <option v-for="t in TIERS" :key="t" :value="t">{{ t }} · {{ modelFor(store.engineList, a.default_engine, t) }}</option>
                                </select>
                            </div>
                        </div>

                        <!-- Their work: steps, then the full list on demand. -->
                        <div style="display: flex; flex-direction: column; gap: 6px">
                            <div v-if="a.steps.length" style="display: flex; gap: 5px; flex-wrap: wrap; align-items: center">
                                <span v-for="st in a.steps" :key="st" class="chip" :style="{ fontSize: '11.5px', color: 'var(--text)', borderColor: `color-mix(in srgb, ${a.color} 45%, var(--border))`, background: `color-mix(in srgb, ${a.color} 10%, var(--panel2))` }">{{ st }}</span>
                            </div>
                            <p v-else style="margin: 0; font-size: 12px; color: var(--muted)">Not used by any workflow yet.</p>
                            <div style="display: flex; gap: 5px; flex-wrap: wrap; align-items: center; font-size: 12px; color: var(--muted)">
                                <span>Skills</span>
                                <RouterLink v-for="sk in skillsOf(a.key)" :key="sk.slug" :to="{ path: '/agents', query: { tab: 'skills', skill: sk.slug } }" class="skilltag" :class="{ off: !sk.enabled }">{{ sk.name }}<template v-if="!sk.enabled"> (off)</template></RouterLink>
                                <button type="button" class="addskill" :aria-label="`Add skill to ${a.name}`" :aria-expanded="otherSkills(a.key).length ? adding === a.key : undefined" @click="addSkill(a.key)">Add skill</button>
                            </div>
                            <div v-if="adding === a.key" role="group" :aria-label="`Skills to add to ${a.name}`" style="display: flex; gap: 6px; flex-wrap: wrap; padding: 8px; border-radius: 8px; background: var(--panel2)">
                                <button v-for="sk in otherSkills(a.key)" :key="sk.slug" type="button" class="btn" style="min-height: 28px; padding: 0 10px; font-size: 12px" @click="give(a.key, sk.slug)">{{ sk.name }}</button>
                                <RouterLink :to="{ path: '/agents', query: { tab: 'skills', for: a.key } }" class="btn" style="min-height: 28px; padding: 0 10px; font-size: 12px; color: var(--accent)">New skill…</RouterLink>
                            </div>
                            <details v-if="a.duties.length" class="duties">
                                <summary style="cursor: pointer; font-size: 12px; color: var(--accent); font-weight: 600">What it does in {{ a.workflowCount }} workflow{{ a.workflowCount === 1 ? '' : 's' }}</summary>
                                <ul style="margin: 8px 0 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 8px">
                                    <li v-for="d in a.duties" :key="d.id" style="padding: 8px 10px; border-radius: 8px; background: var(--panel2); display: flex; flex-direction: column; gap: 4px">
                                        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap; font-size: 12px">
                                            <span style="color: var(--muted)">{{ d.workflow }}</span>
                                            <span aria-hidden="true" style="color: var(--muted)">›</span>
                                            <span style="font-weight: 600">{{ d.step }}</span>
                                            <span class="chip" style="font-size: 10.5px; padding: 0 7px" :style="{ color: d.edits ? 'var(--amber)' : 'var(--muted)' }">{{ d.edits ? 'edits code' : 'read only' }}</span>
                                            <span v-if="d.perStory" class="chip" style="font-size: 10.5px; padding: 0 7px">per story</span>
                                            <span v-if="d.gate" class="chip" style="font-size: 10.5px; padding: 0 7px" title="Can stop for your approval">asks you</span>
                                        </div>
                                        <p v-if="d.task" style="margin: 0; font-size: 12px; line-height: 1.5; color: var(--text)">{{ d.task }}</p>
                                        <div v-if="d.writes || d.when" style="font-size: 11px; color: var(--muted)">
                                            <span v-if="d.writes">Writes <span class="mono">{{ d.writes }}</span></span>
                                            <span v-if="d.writes && d.when"> · </span>
                                            <span v-if="d.when">Only when {{ d.when }}</span>
                                        </div>
                                    </li>
                                </ul>
                            </details>
                        </div>

                        <!-- Activity, then the card's actions at the lower right. -->
                        <footer style="margin-top: auto; border-top: 1px solid var(--border); padding-top: 8px; display: flex; flex-direction: column; gap: 8px">
                            <div style="display: flex; align-items: center; gap: 8px">
                                <span style="flex: 1 1 auto; min-width: 0; font-size: 11.5px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ a.runs_count ?? 0 }} runs · {{ tokens(a.tokens) }} tokens{{ a.last_run_at ? ` · last ${ago(a.last_run_at)}` : '' }}</span>
                                <button type="button" class="btn" style="min-height: 28px; padding: 0 12px; font-size: 12px" :aria-label="`Edit ${a.name}`" @click="editing = a">Edit</button>
                                <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--muted); cursor: pointer">
                                    <button type="button" role="switch" :aria-checked="a.enabled" :aria-label="`${a.name} ${a.enabled ? 'enabled' : 'disabled'}`" :title="a.enabled ? 'On: runs when its step comes up. Click to turn off.' : 'Off: its steps are skipped. Click to turn on.'" :style="{ flex: 'none', width: '34px', height: '20px', borderRadius: '999px', border: 0, padding: '2px', cursor: 'pointer', background: a.enabled ? 'var(--accent)' : 'var(--border)', display: 'flex', justifyContent: a.enabled ? 'flex-end' : 'flex-start' }" @click="toggle(a)">
                                <span aria-hidden="true" style="width: 16px; height: 16px; border-radius: 50%; background: #fff" />
                            </button>
                                    {{ a.enabled ? 'On' : 'Off' }}
                                </label>
                            </div>
                        </footer>
                    </article>
                </div>
            </section>
        </template>
        <AgentEditor v-if="editing" :agent="editing" @saved="onSaved" @close="editing = null" />
    </main>
</template>

<style scoped>
.tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--border); }
.tabs a { display: inline-flex; align-items: center; gap: 7px; min-height: 40px; padding: 0 14px; font-size: 14px; font-weight: 600; color: var(--muted); text-decoration: none; border-bottom: 2px solid transparent; margin-bottom: -1px; }
.tabs a.on { color: var(--text); border-bottom-color: var(--accent); }
.tabs .n { font-size: 11.5px; font-weight: 600; padding: 0 7px; border-radius: 999px; background: var(--panel2); color: var(--muted); }
.skilltag { padding: 1px 9px; border-radius: 7px; border: 1px solid var(--border); background: var(--panel2); color: var(--text); text-decoration: none; }
.skilltag:hover { border-color: var(--accent); }
.skilltag.off { color: var(--muted); }
.addskill { font: inherit; font-size: 12px; font-weight: 600; min-height: 26px; padding: 0 4px; border: 0; background: none; color: var(--accent); cursor: pointer; }
</style>
