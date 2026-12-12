<script setup>
import { computed, onMounted, ref } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import { api } from '../lib/api';
import { ago, tokens } from '../lib/format';

const settings = ref(null);
const checking = ref(false);
const GATE_LABELS = { plan: 'Plan and stories (BA)', architecture: 'Architecture and ADRs', review: 'Code review findings', merge: 'Before commit to a branch' };

const health = computed(() => Object.fromEntries((settings.value?.health?.engines ?? []).map((e) => [e.key, e])));

async function load() {
    settings.value = await api.get('/settings');
}
async function check() {
    checking.value = true;
    await api.post('/health');
    setTimeout(async () => {
        await load();
        checking.value = false;
    }, 4000);
}
onMounted(load);
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <PageHeader title="Settings" sub="Read from config/ghost.php and .env. Ghost never stores CLI logins or shows API keys here.">
            <template #actions><button class="btn btn-p" type="button" :disabled="checking" @click="check">{{ checking ? 'Checking…' : 'Run health check' }}</button></template>
        </PageHeader>

        <template v-if="settings">
            <section class="card" aria-label="Engines" style="padding: 18px; display: flex; flex-direction: column; gap: 12px">
                <div style="display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap">
                    <h2 class="lbl" style="margin: 0">Engines and tiers</h2>
                    <span style="font-size: 12px; color: var(--muted)">{{ settings.health ? `Health checked ${ago(settings.health.checked_at)} · ${settings.health.git ?? 'git missing'}` : 'Health not checked yet' }}</span>
                </div>
                <div style="overflow-x: auto">
                    <table style="width: 100%; border-collapse: collapse; font-size: 13px; min-width: 720px">
                        <thead>
                            <tr style="text-align: left; color: var(--muted)">
                                <th style="padding: 8px; font-weight: 600">Engine</th><th style="padding: 8px; font-weight: 600">Login</th><th style="padding: 8px; font-weight: 600">Health</th>
                                <th style="padding: 8px; font-weight: 600">Deep</th><th style="padding: 8px; font-weight: 600">Standard</th><th style="padding: 8px; font-weight: 600">Fast</th><th style="padding: 8px; font-weight: 600">Monthly cap</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="e in settings.engines" :key="e.key" style="border-top: 1px solid var(--border)">
                                <td style="padding: 8px; font-weight: 600">{{ e.label }} <span class="chip" style="font-size: 11px">{{ e.kind }}</span></td>
                                <td style="padding: 8px; color: var(--muted)">{{ e.auth }}</td>
                                <td style="padding: 8px">
                                    <span v-if="!e.enabled" style="color: var(--muted)">off</span>
                                    <span v-else-if="health[e.key]" :style="{ color: health[e.key].ok ? 'var(--green)' : 'var(--amber)' }">{{ health[e.key].ok ? health[e.key].version ?? 'ok' : health[e.key].detail }}</span>
                                    <span v-else style="color: var(--muted)">not checked</span>
                                </td>
                                <td v-for="t in ['deep', 'standard', 'fast']" :key="t" class="mono" style="padding: 8px; font-size: 12px">
                                    {{ e.tiers[t] === null ? '—' : e.tiers[t]?.model ?? (e.tiers[t]?.effort ? `${e.tiers[t].effort} effort` : 'default') }}
                                </td>
                                <td class="mono" style="padding: 8px; font-size: 12px">{{ e.monthly_budget_usd ? `$${e.spend_usd ?? 0} / $${e.monthly_budget_usd}` : 'plan' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p style="margin: 0; font-size: 12px; color: var(--muted)">
                    Sign in once inside the worker: <span class="mono">docker compose exec worker claude</span> and <span class="mono">docker compose exec worker codex login</span>. Gemini and OpenAI turn on when <span class="mono">GEMINI_API_KEY</span> / <span class="mono">OPENAI_API_KEY</span> are set.
                </p>
            </section>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px">
                <section class="card" style="padding: 18px; display: flex; flex-direction: column; gap: 10px">
                    <h2 class="lbl" style="margin: 0">Routing</h2>
                    <div style="font-size: 13px">Fallback order: <span class="mono">{{ settings.fallback_order.join(' → ') }}</span></div>
                    <div style="display: grid; grid-template-columns: 1fr auto; gap: 4px 12px; font-size: 13px">
                        <template v-for="(tier, agent) in settings.agent_tiers" :key="agent"><span style="color: var(--muted)">{{ agent }}</span><span class="mono">{{ tier }}</span></template>
                    </div>
                    <p style="margin: 0; font-size: 12px; color: var(--muted)">Per project overrides go in <span class="mono">.aiw/config.yaml</span>; per agent on the Agents screen.</p>
                </section>
                <section class="card" style="padding: 18px; display: flex; flex-direction: column; gap: 10px">
                    <h2 class="lbl" style="margin: 0">Defaults for new requests</h2>
                    <div v-for="(on, g) in settings.gates" :key="g" style="display: flex; justify-content: space-between; font-size: 13px"><span>{{ GATE_LABELS[g] ?? g }}</span><span :style="{ color: on ? 'var(--amber)' : 'var(--muted)' }">{{ on ? 'stop for approval' : 'auto' }}</span></div>
                    <div style="display: flex; justify-content: space-between; font-size: 13px; border-top: 1px solid var(--border); padding-top: 8px"><span>Token budget</span><span class="mono">{{ tokens(settings.default_budget_tokens) }}</span></div>
                    <div style="display: flex; justify-content: space-between; font-size: 13px"><span>Fix rounds before asking you</span><span class="mono">{{ settings.max_fix_rounds }}</span></div>
                    <div style="display: flex; justify-content: space-between; font-size: 13px"><span>Agent timeout</span><span class="mono">{{ Math.round(settings.agent_timeout / 60) }} min</span></div>
                </section>
                <section class="card" style="padding: 18px; display: flex; flex-direction: column; gap: 10px">
                    <h2 class="lbl" style="margin: 0">Project folders</h2>
                    <div v-for="r in settings.projects_roots" :key="r" class="mono" style="font-size: 12px">{{ r }}</div>
                    <div v-if="!settings.projects_roots.length" style="color: var(--red); font-size: 13px">GHOST_PROJECTS_ROOT is not set.</div>
                    <p style="margin: 0; font-size: 12px; color: var(--muted)">Bind-mounted at the same path in app and worker. Change it in <span class="mono">.env</span> and restart the stack.</p>
                </section>
            </div>
        </template>
    </main>
</template>
