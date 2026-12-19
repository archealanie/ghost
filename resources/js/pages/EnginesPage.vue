<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import { api } from '../lib/api';
import { ago, tokens, TZ } from '../lib/format';
import { useDashboardStore } from '../stores/dashboard';

const store = useDashboardStore();
const auth = ref(null);
const settings = ref(null);
const checking = ref(false);
const codes = ref({});
const busy = ref({});
const errors = ref({});
const copied = ref('');
let timer = null;

const ACTIVE = ['starting', 'waiting', 'verifying'];
const TIERS = ['deep', 'standard', 'fast'];
const SIGNED_IN = { claude: 'Signed in through the claude CLI inside the worker', codex: 'Signed in through Codex CLI with ChatGPT login' };
const API_TEXT = { gemini: 'Paid API key from .env', openai: 'API key from .env · text only, no tool use' };
const KEY_VAR = { gemini: 'GEMINI_API_KEY', openai: 'OPENAI_API_KEY' };
const WINDOW_LABELS = { five_hour: 'Session (5h)', seven_day: 'Weekly', seven_day_opus: 'Weekly · Opus', seven_day_sonnet: 'Weekly · Sonnet', thirty_day: 'Monthly (30 days)' };
const windowLabel = (w) => WINDOW_LABELS[w.key] ?? (w.hours ? (w.hours % 24 === 0 ? `${w.hours / 24}-day window` : `${w.hours}h window`) : w.key.split('_').join(' '));

/** "resets in 2h 10m" within a day, else "resets Sat 2:00 PM". */
function resetText(iso) {
    if (!iso) return null;
    const ms = new Date(iso).getTime() - Date.now();
    if (ms <= 0) return 'resets now';
    if (ms < 86_400_000) {
        const m = Math.round(ms / 60000);
        return `resets in ${m >= 60 ? `${Math.floor(m / 60)}h ${m % 60}m` : `${m}m`}`;
    }
    // Past a week (e.g. Codex's 30-day free window) the weekday alone is ambiguous: show the date.
    if (ms > 6 * 86_400_000) return `resets ${new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', timeZone: TZ })}`;
    return `resets ${new Date(iso).toLocaleString(undefined, { weekday: 'short', hour: 'numeric', minute: '2-digit', timeZone: TZ })}`;
}

function windowRow(w) {
    const pct = w.used_pct;
    const full = w.status === 'rejected' || (pct ?? 0) >= 100;
    return {
        ...w,
        label: windowLabel(w),
        value: pct === null ? '—' : `${Math.round(pct)}% used`,
        width: `${Math.min(100, pct ?? 0)}%`,
        color: full ? 'var(--red)' : (pct ?? 0) >= 80 ? 'var(--amber)' : 'var(--accent)',
        reset: resetText(w.resets_at),
        ghost: `Ghost: ${w.runs} run${w.runs === 1 ? '' : 's'} · ${tokens(w.tokens)} tokens`,
    };
}
const polling = computed(() => auth.value?.refreshing || (auth.value?.engines ?? []).some((e) => ACTIVE.includes(e.session?.status)));

async function loadAuth() {
    const before = auth.value;
    auth.value = await api.get('/engines/auth');
    // A sign-in finished or a check came back: refresh the sidebar dots.
    const changed = (auth.value.engines ?? []).some((e) => {
        const old = before?.engines?.find((o) => o.key === e.key);
        return old && (old.logged_in !== e.logged_in || old.session?.status !== e.session?.status);
    });
    if (changed) store.loadMeta();
    schedule();
}

function schedule() {
    clearTimeout(timer);
    if (polling.value) timer = setTimeout(loadAuth, 1500);
}

async function act(key, fn) {
    busy.value = { ...busy.value, [key]: true };
    errors.value = { ...errors.value, [key]: '' };
    try {
        await fn();
        await loadAuth();
    } catch (e) {
        errors.value = { ...errors.value, [key]: e.message };
    } finally {
        busy.value = { ...busy.value, [key]: false };
    }
}

function signIn(e) {
    // The CLI's login command clears the current login first: make that a deliberate choice.
    const replace = !!e.a?.logged_in;
    if (replace && !confirm(`${e.label} is signed in. Signing in again signs it out first, and agent runs on ${e.label} fail until you finish. Continue?`)) return;
    act(e.key, () => api.post(`/engines/${e.key}/login`, { replace }));
}
const cancel = (e) => act(e.key, () => api.delete(`/engines/${e.key}/login`));
const submitCode = (e) =>
    act(e.key, async () => {
        await api.post(`/engines/${e.key}/login/code`, { code: (codes.value[e.key] ?? '').trim() });
        codes.value = { ...codes.value, [e.key]: '' };
    });
function signOut(e) {
    if (!confirm(`Sign ${e.label} out of the worker? Agent runs on ${e.label} stop working until you sign in again.`)) return;
    act(e.key, () => api.post(`/engines/${e.key}/logout`));
}
const refresh = () => act('_all', () => api.post('/engines/auth/refresh'));

async function copy(text) {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = text;
        setTimeout(() => (copied.value = ''), 1500);
    } catch {
        /* clipboard blocked: the code is on screen to copy by hand */
    }
}

const left = (iso) => `${Math.max(0, Math.ceil((new Date(iso).getTime() - Date.now()) / 60000))} min`;

/** One card per engine: the Agents-screen card, plus sign-in for CLI engines. */
const cards = computed(() =>
    store.engineList.map((e) => {
        const a = auth.value?.engines?.find((x) => x.key === e.key) ?? null;
        const h = e.health;
        const loggedIn = a ? a.logged_in : null;
        const [stateLabel, tone] = !e.enabled
            ? ['Off', 'muted']
            : h && !h.ok
              ? ['Check', 'amber']
              : a && loggedIn === false
                ? ['Sign in', 'amber']
                : a && loggedIn === null
                  ? [auth.value?.refreshing ? 'Checking' : 'Not checked', 'muted']
                  : ['Ready', 'green'];
        const authText = a
            ? loggedIn
                ? `${SIGNED_IN[e.key] ?? 'Signed in'}${a.detail ? ` · ${a.detail}` : ''}`
                : loggedIn === false ? `Not signed in · ${e.auth}` : e.auth
            : e.enabled ? (API_TEXT[e.key] ?? e.auth) : `Off · set ${KEY_VAR[e.key] ?? 'its API key'} in .env`;
        const budget = e.monthly_budget_usd;
        return {
            ...e,
            a,
            stateLabel,
            stateColor: `var(--${tone})`,
            authText,
            version: h?.ok ? h.version : null,
            healthIssue: h && !h.ok ? h.detail : null,
            spend: budget ? `$${(e.spend_usd ?? 0).toFixed(2)} / $${budget}` : null,
            pct: budget ? `${Math.min(100, ((e.spend_usd ?? 0) / budget) * 100)}%` : '0%',
            windows: (e.usage?.windows ?? []).map(windowRow),
            outOfQuota: e.out_of_quota
                ? `Out of quota until ${new Date(e.out_of_quota.until).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: TZ })}. Ghost sends its steps to another engine until then.`
                : null,
            limitsAt: e.usage?.updated_at ?? null,
            models: TIERS.filter((t) => e.tiers?.[t] !== null).map((t) => ({
                tier: t,
                model: e.tiers?.[t]?.model ?? (e.tiers?.[t]?.effort ? `${e.tiers[t].effort} effort` : 'default'),
            })),
        };
    }),
);

async function loadSettings() {
    settings.value = await api.get('/settings');
}
async function check() {
    checking.value = true;
    await api.post('/health');
    setTimeout(async () => {
        await loadSettings();
        await store.loadMeta();
        checking.value = false;
    }, 4000);
}

onMounted(async () => {
    await Promise.all([loadAuth(), loadSettings(), store.loadMeta()]);
    // Check sign-ins when the screen opens, unless that happened in the last few minutes.
    const fresh = auth.value?.checked_at && Date.now() - new Date(auth.value.checked_at).getTime() < 5 * 60 * 1000;
    if (!fresh && !auth.value?.refreshing) refresh();
});
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <PageHeader title="Engines" sub="Sign the agent CLIs in and check them. Each CLI runs its own sign-in; Ghost only shows you its link and code.">
            <template #actions>
                <button class="btn" type="button" :disabled="busy._all || auth?.refreshing" @click="refresh">{{ auth?.refreshing ? 'Checking sign-in…' : 'Check sign-in' }}</button>
                <button class="btn btn-p" type="button" :disabled="checking" @click="check">{{ checking ? 'Checking…' : 'Run health check' }}</button>
            </template>
        </PageHeader>

        <section aria-label="Engines" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(270px, 1fr)); gap: 12px; align-items: start">
            <article v-for="e in cards" :key="e.key" class="card" style="padding: 14px 16px; display: flex; flex-direction: column; gap: 8px">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px">
                    <span style="font-weight: 700; font-size: 15px">{{ e.label }}</span>
                    <span :style="{ fontSize: '12px', fontWeight: 600, color: e.stateColor, display: 'inline-flex', alignItems: 'center', gap: '6px' }"><span class="dot" :style="{ background: e.stateColor }" />{{ e.stateLabel }}</span>
                </div>
                <div style="font-size: 12px; color: var(--muted)">{{ e.authText }}<span v-if="e.version" class="mono"> · {{ e.version }}</span></div>
                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 12px">
                    <span style="font-weight: 600">{{ e.product }}</span>
                    <span v-if="e.runs" class="chip mono" style="font-size: 11px">{{ e.runs }}</span>
                </div>
                <div v-if="e.healthIssue" style="font-size: 12px; color: var(--amber)">{{ e.healthIssue }}</div>
                <p v-if="e.outOfQuota" role="status" style="margin: 0; font-size: 12px; font-weight: 600; color: var(--amber)">{{ e.outOfQuota }}</p>
                <!-- Subscription engines: plan windows as the CLI reports them, plus what Ghost used in each -->
                <template v-if="e.windows.length">
                    <div v-for="w in e.windows" :key="w.key" style="display: flex; flex-direction: column; gap: 4px">
                        <div style="display: flex; justify-content: space-between; font-size: 12px"><span style="color: var(--muted)">{{ w.label }}</span><span class="mono" :style="{ color: w.color === 'var(--accent)' ? undefined : w.color }">{{ w.value }}</span></div>
                        <div style="height: 5px; background: var(--border); border-radius: 5px; overflow: hidden"><div :style="{ height: '5px', width: w.width, background: w.color }" /></div>
                        <div style="display: flex; justify-content: space-between; gap: 8px; font-size: 11px; color: var(--muted)"><span>{{ w.reset ?? '' }}</span><span class="mono">{{ w.ghost }}</span></div>
                    </div>
                    <div style="font-size: 11px; color: var(--muted)">{{ e.limitsAt ? `Plan limits as of ${ago(e.limitsAt)}, from the last ${e.label} run · account-wide` : `Plan limits show after the first ${e.label} run` }}</div>
                </template>
                <template v-else>
                    <div style="display: flex; justify-content: space-between; font-size: 12px"><span style="color: var(--muted)">Spend this month</span><span class="mono">{{ e.spend ?? '—' }}</span></div>
                    <div style="height: 5px; background: var(--border); border-radius: 5px; overflow: hidden"><div :style="{ height: '5px', width: e.pct, background: 'var(--accent)' }" /></div>
                </template>
                <div style="display: flex; gap: 4px; flex-wrap: wrap">
                    <span v-for="m in e.models" :key="m.tier" class="chip" style="font-size: 11px" :title="`${m.tier} tier`"><span style="opacity: 0.7">{{ m.tier }}</span><span class="mono" style="color: var(--text)">{{ m.model }}</span></span>
                </div>

                <!-- Sign-in (CLI engines) -->
                <template v-if="e.a">
                    <div v-if="e.a.session && ACTIVE.includes(e.a.session.status)" style="display: flex; flex-direction: column; gap: 8px; padding: 10px; border-radius: 8px; background: var(--panel2); margin-top: 4px">
                        <p v-if="e.a.session.status === 'starting'" style="margin: 0; font-size: 12px">Starting the {{ e.label }} sign-in…</p>
                        <template v-else-if="e.a.session.status === 'waiting'">
                            <div class="lbl">1 · Open the sign-in page</div>
                            <a class="btn btn-p" :href="e.a.session.url" target="_blank" rel="noopener noreferrer" style="align-self: flex-start; min-height: 32px">Open {{ e.label }} sign-in ↗</a>
                            <template v-if="e.a.session.user_code">
                                <div class="lbl">2 · Enter this code there</div>
                                <div style="display: flex; align-items: center; gap: 8px">
                                    <span class="mono" style="font-size: 20px; font-weight: 700; letter-spacing: 0.08em">{{ e.a.session.user_code }}</span>
                                    <button class="btn" type="button" style="min-height: 28px" @click="copy(e.a.session.user_code)">{{ copied === e.a.session.user_code ? 'Copied' : 'Copy' }}</button>
                                </div>
                                <p style="margin: 0; font-size: 11px; color: var(--muted)">Updates by itself once you approve.</p>
                            </template>
                            <form v-if="e.a.needs_code" style="display: flex; flex-direction: column; gap: 6px" @submit.prevent="submitCode(e)">
                                <label class="lbl" :for="`code-${e.key}`">2 · Paste the code the page shows</label>
                                <div style="display: flex; gap: 6px">
                                    <input :id="`code-${e.key}`" v-model="codes[e.key]" class="mono" autocomplete="off" spellcheck="false" placeholder="Code from the browser" style="flex: 1 1 auto; min-width: 0" />
                                    <button class="btn btn-p" type="submit" style="min-height: 32px" :disabled="busy[e.key] || !(codes[e.key] ?? '').trim()">Submit</button>
                                </div>
                            </form>
                            <p v-if="e.a.session.error" style="margin: 0; color: var(--amber); font-size: 12px">{{ e.a.session.error }}</p>
                        </template>
                        <p v-else style="margin: 0; font-size: 12px">Checking the code with {{ e.label }}…</p>
                        <p style="margin: 0; font-size: 11px; color: var(--muted)">Expires in {{ left(e.a.session.expires_at) }}.</p>
                    </div>
                    <p v-else-if="e.a.session?.status === 'done' && e.a.logged_in" style="margin: 0; color: var(--green); font-size: 12px">Signed in. Agent runs on {{ e.label }} can start.</p>
                    <div v-else-if="['failed', 'expired'].includes(e.a.session?.status)" style="font-size: 12px; color: var(--red)">
                        {{ e.a.session.status === 'expired' ? 'The sign-in expired. Start again.' : 'Sign-in did not finish.' }}
                        <pre v-if="e.a.session.error" class="mono" style="margin: 4px 0 0; white-space: pre-wrap; font-size: 11px; color: var(--muted)">{{ e.a.session.error }}</pre>
                    </div>
                    <p v-if="errors[e.key]" style="margin: 0; color: var(--red); font-size: 12px">{{ errors[e.key] }}</p>
                    <div style="display: flex; gap: 6px; justify-content: flex-end; border-top: 1px solid var(--border); padding-top: 10px; margin-top: 2px">
                        <button v-if="e.a.session && ACTIVE.includes(e.a.session.status)" class="btn" type="button" style="min-height: 32px" :disabled="busy[e.key]" @click="cancel(e)">Cancel</button>
                        <template v-else>
                            <button v-if="e.a.logged_in" class="btn" type="button" style="min-height: 32px" :disabled="busy[e.key]" @click="signOut(e)">Sign out</button>
                            <button class="btn" :class="{ 'btn-p': !e.a.logged_in }" type="button" style="min-height: 32px" :disabled="busy[e.key]" @click="signIn(e)">{{ e.a.logged_in ? 'Sign in again' : 'Sign in' }}</button>
                        </template>
                    </div>
                </template>
            </article>
        </section>

        <p style="margin: -8px 0 0; font-size: 12px; color: var(--muted)">
            Sign-in {{ auth?.checked_at ? `checked ${ago(auth.checked_at)}` : 'not checked yet' }} ·
            {{ settings?.health ? `health checked ${ago(settings.health.checked_at)} · ${settings.health.git ?? 'git missing'}` : 'health not checked yet' }}.
            Logins stay in the worker's login volumes; Ghost never reads or stores the tokens. Gemini and OpenAI use API keys from <span class="mono">.env</span> instead of a sign-in.
        </p>
    </main>
</template>
