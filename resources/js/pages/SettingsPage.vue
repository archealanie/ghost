<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import CardSave from '../components/CardSave.vue';
import PageHeader from '../components/PageHeader.vue';
import { api } from '../lib/api';

/**
 * Ghost-wide settings. Editable ones are saved over the config/.env defaults (Reset brings the
 * default back); fixed ones are set by the stack or by design and only shown, with the reason.
 */
const data = ref(null);
const error = ref(''); // loading the page
// Each card saves its own fields.
const CARDS = {
    eng: ['fallback_order'],
    req: ['gates', 'default_budget_tokens', 'budget_per_story', 'max_stories'],
    run: ['agent_timeout', 'stop_grace_seconds', 'timezone'],
    git: ['commit_name', 'commit_email'],
};
const cards = reactive(Object.fromEntries(Object.keys(CARDS).map((c) => [c, { busy: false, saved: false, error: '' }])));

const GATES = [
    ['design', 'Choose a UI design (new projects)'],
    ['plan', 'Plan and stories (BA)'],
    ['architecture', 'Architecture and ADRs'],
    ['environment', 'Docker and database setup (new projects)'],
    ['review', 'Code review findings'],
    ['handoff', 'Ready for you (suggestions card)'],
];
const short = (n) => (n >= 1e6 ? `${+(n / 1e6).toFixed(2)}m` : `${Math.round(n / 1e3)}k`);
const parse = (v) => {
    const m = String(v).trim().toLowerCase().match(/^([\d.]+)\s*([km]?)$/);
    return m ? Math.round(parseFloat(m[1]) * ({ k: 1e3, m: 1e6 }[m[2]] ?? 1)) : NaN;
};
const ZONES = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : [];

// The form, as text where you type it; toForm/fromForm convert to what the API stores.
const form = reactive({ fallback_order: [], gates: {}, default_budget_tokens: '', budget_per_story: '', max_stories: '', agent_timeout: '', stop_grace_seconds: '', timezone: '', commit_name: '', commit_email: '' });
function toForm(v) {
    return {
        fallback_order: [...v.fallback_order],
        gates: { ...v.gates },
        default_budget_tokens: short(v.default_budget_tokens),
        budget_per_story: short(v.budget_per_story),
        max_stories: String(v.max_stories),
        agent_timeout: String(Math.round(v.agent_timeout / 60)),
        stop_grace_seconds: String(v.stop_grace_seconds),
        timezone: v.timezone,
        commit_name: v.commit_name ?? '',
        commit_email: v.commit_email ?? '',
    };
}
function fromForm() {
    return {
        fallback_order: [...form.fallback_order],
        gates: { ...form.gates },
        default_budget_tokens: parse(form.default_budget_tokens),
        budget_per_story: parse(form.budget_per_story),
        max_stories: Number(form.max_stories),
        agent_timeout: Math.round(Number(form.agent_timeout) * 60),
        stop_grace_seconds: Number(form.stop_grace_seconds),
        timezone: form.timezone.trim(),
        commit_name: form.commit_name.trim(),
        commit_email: form.commit_email.trim(),
    };
}
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const defaults = computed(() => data.value?.defaults ?? {});
const current = computed(() => (data.value ? fromForm() : {}));
const isDefault = (name) => same(current.value[name], defaults.value[name]);
const changed = computed(() => (data.value ? Object.keys(form).filter((k) => !same(current.value[k], data.value.values[k])) : []));
const dirty = (card) => CARDS[card].some((k) => changed.value.includes(k));
function reset(name) {
    const f = toForm(defaults.value);
    form[name] = f[name];
}

async function load() {
    data.value = await api.get('/settings');
    Object.assign(form, toForm(data.value.values));
}
onMounted(() => load().catch((e) => (error.value = e.message)));
// Put one card's fields back to what is saved; other cards keep their unsaved edits.
function discard(card) {
    const f = toForm(data.value.values);
    for (const k of CARDS[card]) form[k] = f[k];
    cards[card].error = '';
}

async function save(card) {
    const c = cards[card];
    const v = current.value;
    if (card === 'req' && [v.default_budget_tokens, v.budget_per_story].some(Number.isNaN)) return (c.error = 'Budgets are numbers like 800k or 1.2m.');
    c.error = '';
    c.busy = true;
    try {
        // A value back at its default is sent as null: the override goes and the default applies again.
        const patch = Object.fromEntries(CARDS[card].filter((k) => changed.value.includes(k)).map((k) => [k, isDefault(k) ? null : v[k]]));
        data.value = await api.patch('/settings', patch);
        discard(card);
        c.saved = true;
        setTimeout(() => (c.saved = false), 2000);
    } catch (e) {
        c.error = e.message;
    } finally {
        c.busy = false;
    }
}

// Fallback order: move an engine up or down.
const engine = (key) => data.value?.engines.find((e) => e.key === key) ?? { key, label: key };
function move(i, by) {
    const list = form.fallback_order;
    [list[i], list[i + by]] = [list[i + by], list[i]];
}
const status = (e) => (!e.enabled ? ['off', 'var(--muted)'] : e.out_of_quota ? ['out of quota', 'var(--amber)'] : ['on', 'var(--green)']);
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 20px">
        <PageHeader title="Settings" sub="How Ghost works in every project." />

        <p v-if="!data && !error" style="margin: 0; color: var(--muted)">Loading…</p>

        <template v-if="data">
            <div class="sgrid">
                <div class="stack">
                    <!-- Engines -->
                    <section class="card sec" aria-labelledby="eng-h">
                        <div class="head">
                            <h2 id="eng-h" class="lbl">Engine fallback order</h2>
                            <button v-if="!isDefault('fallback_order')" type="button" class="reset" @click="reset('fallback_order')">Reset</button>
                        </div>
                        <p class="hint">When the routed engine is off, out of quota or over budget, the step goes to the next one in this order.</p>
                        <ol class="order">
                            <li v-for="(key, i) in form.fallback_order" :key="key">
                                <span class="mono n">{{ i + 1 }}</span>
                                <span style="flex: 1 1 auto; font-weight: 600">{{ engine(key).product ?? engine(key).label }}</span>
                                <span class="state" :style="{ color: status(engine(key))[1] }">{{ status(engine(key))[0] }}</span>
                                <button type="button" class="btn mv" :disabled="i === 0" :aria-label="`Move ${engine(key).label} up`" @click="move(i, -1)">↑</button>
                                <button type="button" class="btn mv" :disabled="i === form.fallback_order.length - 1" :aria-label="`Move ${engine(key).label} down`" @click="move(i, 1)">↓</button>
                            </li>
                        </ol>
                        <p class="hint">Sign-in, models per tier and API budgets: <RouterLink to="/engines">Engines</RouterLink>. Engine per agent: <RouterLink to="/agents">Agents</RouterLink>.</p>
                        <CardSave :dirty="dirty('eng')" v-bind="cards.eng" @save="save('eng')" @discard="discard('eng')" />
                    </section>

                    <!-- Who commits -->
                    <section class="card sec" aria-labelledby="git-h">
                        <div class="head"><h2 id="git-h" class="lbl">Commit as</h2></div>
                        <p class="hint">Goes into the commit command Ghost suggests at the end of a run, as author and committer. Leave empty to use the name and email in your own git config.</p>
                        <div class="row3">
                            <label class="field">
                                <span class="name">Name <button v-if="!isDefault('commit_name')" type="button" class="reset" @click.prevent="reset('commit_name')">Reset</button></span>
                                <input v-model="form.commit_name" maxlength="100" autocomplete="name" :placeholder="defaults.commit_name || 'From your git config'" />
                            </label>
                            <label class="field">
                                <span class="name">Email <button v-if="!isDefault('commit_email')" type="button" class="reset" @click.prevent="reset('commit_email')">Reset</button></span>
                                <input v-model="form.commit_email" type="email" maxlength="190" autocomplete="email" :placeholder="defaults.commit_email || 'From your git config'" />
                            </label>
                        </div>
                        <CardSave :dirty="dirty('git')" v-bind="cards.git" @save="save('git')" @discard="discard('git')" />
                    </section>
                </div>

                <!-- New requests -->
                <section class="card sec" aria-labelledby="req-h">
                    <div class="head">
                        <h2 id="req-h" class="lbl">New requests</h2>
                    </div>
                    <fieldset class="field gates">
                        <legend class="name">Stop for my approval after <button v-if="!isDefault('gates')" type="button" class="reset" @click="reset('gates')">Reset</button></legend>
                        <label v-for="[id, label] in GATES" :key="id" class="check">
                            <input v-model="form.gates[id]" type="checkbox" />{{ label }}
                        </label>
                    </fieldset>
                    <div class="row3">
                        <label class="field">
                            <span class="name">Token budget <button v-if="!isDefault('default_budget_tokens')" type="button" class="reset" @click.prevent="reset('default_budget_tokens')">Reset</button></span>
                            <input v-model="form.default_budget_tokens" placeholder="800k" />
                            <span class="hint">Default {{ short(defaults.default_budget_tokens) }}</span>
                        </label>
                        <label class="field">
                            <span class="name">Extra per story <button v-if="!isDefault('budget_per_story')" type="button" class="reset" @click.prevent="reset('budget_per_story')">Reset</button></span>
                            <input v-model="form.budget_per_story" placeholder="500k" />
                            <span class="hint">Added for each build story</span>
                        </label>
                        <label class="field">
                            <span class="name">Max stories <button v-if="!isDefault('max_stories')" type="button" class="reset" @click.prevent="reset('max_stories')">Reset</button></span>
                            <input v-model="form.max_stories" type="number" min="1" max="50" />
                            <span class="hint">Small ones are merged to fit</span>
                        </label>
                    </div>
                    <CardSave :dirty="dirty('req')" v-bind="cards.req" @save="save('req')" @discard="discard('req')" />
                </section>

                <!-- Runs -->
                <section class="card sec wide" aria-labelledby="run-h">
                    <div class="head"><h2 id="run-h" class="lbl">Runs</h2></div>
                    <div class="row3">
                        <label class="field">
                            <span class="name">Step timeout <button v-if="!isDefault('agent_timeout')" type="button" class="reset" @click.prevent="reset('agent_timeout')">Reset</button></span>
                            <span class="unit"><input v-model="form.agent_timeout" type="number" min="1" max="360" /> min</span>
                            <span class="hint">Longest one agent step may run</span>
                        </label>
                        <label class="field">
                            <span class="name">Stop grace <button v-if="!isDefault('stop_grace_seconds')" type="button" class="reset" @click.prevent="reset('stop_grace_seconds')">Reset</button></span>
                            <span class="unit"><input v-model="form.stop_grace_seconds" type="number" min="1" max="60" /> s</span>
                            <span class="hint">Ctrl+C → SIGTERM → SIGKILL, this far apart</span>
                        </label>
                        <label class="field">
                            <span class="name">Time zone <button v-if="!isDefault('timezone')" type="button" class="reset" @click.prevent="reset('timezone')">Reset</button></span>
                            <input v-model="form.timezone" list="zones" />
                            <datalist id="zones"><option v-for="z in ZONES" :key="z" :value="z" /></datalist>
                            <span class="hint">For times in the app and quota resets</span>
                        </label>
                    </div>
                    <CardSave :dirty="dirty('run')" v-bind="cards.run" @save="save('run')" @discard="discard('run')" />
                </section>

                <!-- Fixed -->
                <section class="card sec locked wide" aria-labelledby="fix-h">
                    <div class="head">
                        <h2 id="fix-h" class="lbl"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2" /><path d="M8 11V7a4 4 0 0 1 8 0v4" /></svg> Fixed</h2>
                    </div>
                    <div class="fxrow">
                        <div class="fx">
                            <div class="name">Git: suggest only</div>
                            <div class="hint">By design. Ghost never branches, commits, pushes, resets or stashes; agents run with a git shim that refuses those commands, and a run pauses if HEAD moves anyway. You get branch, commit and PR text to copy.</div>
                        </div>
                        <div class="fx">
                            <div class="name">Project folders</div>
                            <div v-for="r in data.fixed.projects_roots" :key="r" class="mono" style="font-size: 12px">{{ r }}</div>
                            <div v-if="!data.fixed.projects_roots.length" style="color: var(--red); font-size: 13px">GHOST_PROJECTS_ROOT is not set.</div>
                            <div class="hint">Mounted into the containers. Change <span class="mono">GHOST_PROJECTS_ROOT</span> in <span class="mono">.env</span>, then restart the stack.</div>
                        </div>
                        <div class="fx">
                            <div class="name">Agent jail: {{ data.fixed.jail ? 'on' : 'off' }}</div>
                            <div class="hint">Each agent can open only its own project folder. Set by <span class="mono">GHOST_AGENT_JAIL</span> in <span class="mono">.env</span>.</div>
                        </div>
                    </div>
                </section>
            </div>
        </template>

        <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
    </main>
</template>

<style scoped>
/* Two columns of equal height, then full-width cards: no holes between cards of different heights. */
.sgrid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
.stack { display: flex; flex-direction: column; gap: 16px; min-width: 0; }
.stack > :last-child { flex: 1 0 auto; }
.wide { grid-column: 1 / -1; }
.fxrow { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 14px 24px; }
@media (max-width: 1100px) {
    .sgrid { grid-template-columns: minmax(0, 1fr); }
}
.sec { padding: 18px; display: flex; flex-direction: column; gap: 12px; }
.head { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
.head .lbl { margin: 0; display: inline-flex; align-items: center; gap: 6px; }
.hint { margin: 0; font-size: 12px; color: var(--muted); line-height: 1.45; }
.name { font-size: 13px; font-weight: 600; display: flex; align-items: center; gap: 8px; }
.field { display: flex; flex-direction: column; gap: 6px; border: 0; padding: 0; margin: 0; min-width: 0; }
.field input { width: 100%; box-sizing: border-box; }
.row3 { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 14px; }
.check { display: flex; gap: 10px; align-items: center; font-size: 13px; min-height: 28px; cursor: pointer; }
.check input { width: 16px; height: 16px; padding: 0; }
/* The card is as high as its neighbours: the check list takes the extra room. */
.gates { flex: 1 1 auto; }
.gates .check { flex: 1 1 auto; }
.unit { display: flex; align-items: center; gap: 6px; font-size: 13px; color: var(--muted); }
.reset { font: inherit; font-size: 11.5px; font-weight: 600; color: var(--accent); background: none; border: 0; padding: 0; cursor: pointer; }
.order { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
.order li { display: flex; align-items: center; gap: 10px; padding: 6px 8px 6px 12px; border-radius: 10px; background: var(--panel2); font-size: 13px; }
.order .n { color: var(--muted); width: 14px; }
.state { font-size: 12px; font-weight: 600; }
.mv { min-height: 28px; min-width: 32px; padding: 0; }
.locked { background: color-mix(in srgb, var(--panel2) 50%, var(--panel)); }
.fx { display: flex; flex-direction: column; gap: 4px; min-width: 0; overflow-wrap: anywhere; }
</style>
