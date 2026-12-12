<script setup>
import { computed, onMounted, ref } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import { useDashboardStore } from '../stores/dashboard';
import { useOrgState } from '../composables/useOrgState';
import { ENGINE_LABELS, STEP_TASKS, modelFor, phaseColor } from '../lib/agents';
import { api } from '../lib/api';
import { ago, tokens } from '../lib/format';

const store = useDashboardStore();
const org = useOrgState(store);
const list = ref([]);
const error = ref('');
const TIERS = ['deep', 'standard', 'fast'];

const RULES = {
    pm: 'Standard tier; bumped to deep for high-complexity requests.',
    ba: 'Standard tier for stories and acceptance criteria.',
    architect: 'Always the deep tier: design decisions with trade-offs.',
    backend: 'Standard tier; escalates one tier after a failed attempt.',
    frontend: 'Standard tier; escalates one tier after a failed attempt.',
    devops: 'Standard tier for config, Docker and shell work.',
    reviewer: 'Deep tier, and never the same vendor that wrote the code.',
    qa: 'Standard tier, runs the suite and writes missing tests.',
    security: 'Deep tier; runs only when the work touches auth, input, uploads or queries.',
    writer: 'Fast tier: docs and changelogs are cheap-model work.',
};

const engines = computed(() =>
    store.engineList.map((e) => {
        const h = e.health;
        const ready = e.enabled && (h ? h.ok : true);
        const budget = e.monthly_budget_usd;
        return {
            ...e,
            ready,
            stateLabel: !e.enabled ? 'Off' : h && !h.ok ? 'Check' : 'Ready',
            stateColor: !e.enabled ? 'var(--muted)' : h && !h.ok ? 'var(--amber)' : 'var(--green)',
            authText:
                { claude: 'Signed in through the claude CLI inside the worker', codex: 'Signed in through Codex CLI with ChatGPT login', gemini: 'Paid API key from .env', openai: 'API key from .env · text only, no tool use' }[e.key] ?? e.auth,
            usageLabel: budget ? 'Spend this month' : 'Billing',
            usage: budget ? `$${(e.spend_usd ?? 0).toFixed(2)} / $${budget}` : 'your plan',
            pct: budget ? `${Math.min(100, ((e.spend_usd ?? 0) / budget) * 100)}%` : '0%',
            models: TIERS.map((t) => modelFor(store.engineList, e.key, t)).filter((m, i, a) => a.indexOf(m) === i),
            version: h?.version,
        };
    }),
);

const agents = computed(() =>
    list.value.map((a) => {
        const st = org.status.value[a.key] ?? 'idle';
        const last = store.activity.find((r) => r.agent_key === a.key);
        const map = { working: ['Working', '--blue'], done: ['Done', '--green'], failed: ['Failed', '--red'], 'waiting on you': ['Needs you', '--amber'], idle: ['Idle', '--muted'] };
        const [label, v] = map[st] ?? map.idle;
        const engine = a.default_engine;
        const tier = a.tier;
        return {
            ...a,
            initials: a.name.split(' ').map((w) => w[0]).join('').slice(0, 2).toUpperCase(),
            sLabel: label,
            sColor: `var(${v})`,
            sBg: `color-mix(in srgb, var(${v}) 15%, transparent)`,
            task: last ? `${last.status === 'running' ? 'Now' : 'Last'}: ${STEP_TASKS[last.step] ?? last.step}${last.artifact ? ` → ${last.artifact}` : ''}` : 'No runs yet in this project',
            engineLabel: `${ENGINE_LABELS[engine] ?? engine} · ${modelFor(store.engineList, engine, tier)}${a.pinned ? ' (pinned)' : ''}`,
            rule: RULES[a.key] ?? 'Router decides.',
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
const setAuto = (a) => save(a, { default_engine: a.auto_engine, tier: null });
const setManual = (a) => save(a, { tier: a.tier });
const allAuto = () => Promise.all(list.value.filter((a) => a.pinned).map(setAuto));

async function toggle(a) {
    await save(a, { enabled: !a.enabled });
}

async function checkHealth() {
    await api.post('/health');
    setTimeout(() => store.loadMeta(), 4000);
}

onMounted(async () => {
    if (!store.project && store.projectId) store.load();
    list.value = await api.get('/agents');
    store.loadMeta();
});
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <PageHeader title="Agents" sub="Nine roles, with Dev split into Backend and Frontend. Each runs on whichever engine the router picks, or the one you pin." />

        <section aria-label="Engines" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px">
            <div v-for="e in engines" :key="e.key" class="card" style="padding: 14px 16px; display: flex; flex-direction: column; gap: 8px">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px">
                    <span style="font-weight: 700; font-size: 15px">{{ e.label }}</span>
                    <span :style="{ fontSize: '12px', fontWeight: 600, color: e.stateColor, display: 'inline-flex', alignItems: 'center', gap: '6px' }"><span class="dot" :style="{ background: e.stateColor }" />{{ e.stateLabel }}</span>
                </div>
                <div style="font-size: 12px; color: var(--muted)">{{ e.authText }}<span v-if="e.version" class="mono"> · {{ e.version }}</span></div>
                <div style="display: flex; justify-content: space-between; font-size: 12px"><span style="color: var(--muted)">{{ e.usageLabel }}</span><span class="mono">{{ e.usage }}</span></div>
                <div style="height: 5px; background: var(--border); border-radius: 5px; overflow: hidden"><div :style="{ height: '5px', width: e.pct, background: 'var(--accent)' }" /></div>
                <div style="display: flex; gap: 4px; flex-wrap: wrap"><span v-for="m in e.models" :key="m" class="chip" style="font-size: 11px">{{ m }}</span></div>
            </div>
        </section>

        <section class="card" aria-label="Routing policy" style="padding: 16px 18px; display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-start; justify-content: space-between">
            <div style="flex: 1 1 420px; min-width: 0">
                <div class="lbl">Auto routing rules</div>
                <ul style="margin: 8px 0 0; padding-left: 18px; font-size: 13px; display: flex; flex-direction: column; gap: 4px">
                    <li>Architecture, review and security: the deep tier (strongest reasoning model).</li>
                    <li>Code edits: standard tier. Escalate one tier after a failed attempt or on COMPLEXITY: high.</li>
                    <li>The reviewer runs on another vendor than the developer, for a second opinion.</li>
                    <li>Docs and summaries: fast tier. A rate-limited or over-budget engine falls back to the next (Claude, Codex, Gemini).</li>
                    <li>Per project: pin agents in <span class="mono">.aiw/config.yaml</span>; per story: <span class="mono">engine:</span> / <span class="mono">tier:</span> lines in the story.</li>
                </ul>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap">
                <button class="btn" type="button" @click="allAuto">Set all to Auto</button>
                <button class="btn" type="button" @click="checkHealth">Run health check</button>
                <RouterLink class="btn" to="/settings">Edit rules</RouterLink>
            </div>
        </section>
        <p v-if="error" role="alert" style="margin: 0; color: var(--red)">{{ error }}</p>

        <section aria-label="Agents" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 16px">
            <article v-for="a in agents" :key="a.id" class="card" :style="{ padding: '16px', display: 'flex', flexDirection: 'column', gap: '12px', opacity: a.enabled ? 1 : 0.6 }">
                <div style="display: flex; gap: 12px; align-items: flex-start">
                    <span aria-hidden="true" :style="{ width: '40px', height: '40px', borderRadius: '10px', flex: 'none', display: 'flex', alignItems: 'center', justifyContent: 'center', fontWeight: 700, fontSize: '13px', background: `color-mix(in srgb, ${a.color} 18%, transparent)`, color: a.color }">{{ a.initials }}</span>
                    <div style="flex-grow: 1; min-width: 0">
                        <h2 style="margin: 0; font-size: 15px; font-weight: 600">{{ a.name }}</h2>
                        <div style="font-size: 12px; color: var(--muted)">{{ a.role }}</div>
                    </div>
                    <span class="chip" :style="{ color: a.sColor, background: a.sBg, borderColor: 'transparent', fontWeight: 600 }"><span class="dot" :style="{ background: a.sColor }" />{{ a.sLabel }}</span>
                </div>
                <div style="font-size: 13px; min-height: 38px; overflow-wrap: anywhere">{{ a.task }}</div>
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; border-top: 1px solid var(--border); padding-top: 12px">
                    <span style="font-size: 13px"><span style="color: var(--muted)">Engine</span> <span style="font-weight: 600">{{ a.engineLabel }}</span></span>
                    <div role="group" aria-label="Model selection" style="display: inline-flex; background: var(--panel2); border: 1px solid var(--border); border-radius: 8px; padding: 2px">
                        <button type="button" :aria-pressed="!a.pinned" :style="{ font: 'inherit', fontSize: '12px', fontWeight: 600, minHeight: '30px', padding: '0 12px', border: 0, borderRadius: '6px', cursor: 'pointer', background: !a.pinned ? 'var(--accent)' : 'transparent', color: !a.pinned ? 'var(--accentText)' : 'var(--muted)' }" @click="setAuto(a)">Auto</button>
                        <button type="button" :aria-pressed="a.pinned" :style="{ font: 'inherit', fontSize: '12px', fontWeight: 600, minHeight: '30px', padding: '0 12px', border: 0, borderRadius: '6px', cursor: 'pointer', background: a.pinned ? 'var(--accent)' : 'transparent', color: a.pinned ? 'var(--accentText)' : 'var(--muted)' }" @click="setManual(a)">Manual</button>
                    </div>
                </div>
                <div v-if="!a.pinned" style="font-size: 12px; color: var(--muted); background: var(--panel2); border-radius: 8px; padding: 8px 10px">Auto: {{ a.rule }}</div>
                <div v-else style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px">
                    <select :aria-label="`Engine for ${a.name}`" :value="a.default_engine" @change="save(a, { default_engine: $event.target.value, tier: a.tier })">
                        <option v-for="e in store.engineList" :key="e.key" :value="e.key" :disabled="!e.enabled">{{ e.label }}{{ e.enabled ? '' : ' (off)' }}</option>
                    </select>
                    <select :aria-label="`Tier for ${a.name}`" :value="a.tier" @change="save(a, { tier: $event.target.value })">
                        <option v-for="t in TIERS" :key="t" :value="t">{{ t }} · {{ modelFor(store.engineList, a.default_engine, t) }}</option>
                    </select>
                </div>
                <div style="display: flex; justify-content: space-between; align-items: center; font-size: 12px; color: var(--muted)">
                    <span>{{ a.runs_count ?? 0 }} runs{{ a.last_run_at ? ` · last ${ago(a.last_run_at)}` : '' }}</span>
                    <span>{{ tokens(a.tokens) }} tokens</span>
                </div>
                <label style="display: flex; gap: 8px; align-items: center; font-size: 12px; color: var(--muted); cursor: pointer">
                    <input type="checkbox" :checked="a.enabled" style="width: 16px; height: 16px; padding: 0" @change="toggle(a)" />Enabled
                </label>
            </article>
        </section>
    </main>
</template>
