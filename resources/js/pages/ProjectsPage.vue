<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { ago } from '../lib/format';
import PageHeader from '../components/PageHeader.vue';
import OnboardCard from '../components/OnboardCard.vue';
import EnvironmentCard from '../components/EnvironmentCard.vue';

const store = useDashboardStore();
const { projects, overview } = storeToRefs(store);
const route = useRoute();
const router = useRouter();
const showOnboard = ref(route.query.onboard === '1' || false);
const envFor = ref(null); // project whose Docker and database card is open

const PILLS = {
    running: ['Running', '--info'],
    queued: ['Running', '--info'],
    paused: ['Paused', '--amber'],
    needs_approval: ['Needs approval', '--amber'],
    idle: ['Idle', '--muted'],
    setup: ['New · not started', '--accent'],
    failed: ['Failed', '--red'],
};

const cards = computed(() =>
    projects.value.map((p) => {
        const r = p.latest_request;
        const status = !r ? 'setup' : ['running', 'queued', 'needs_approval', 'paused', 'failed'].includes(r.status) ? r.status : 'idle';
        const [label, v] = PILLS[status];
        return { ...p, sLabel: label, sColor: `var(${v})`, sBg: `color-mix(in srgb, var(${v}) 15%, transparent)`, last: r ? ago(r.updated_at) : '—' };
    }),
);

const stats = computed(() => {
    const o = overview.value ?? {};
    const tin = o.tokens_in ?? 0;
    const tout = o.tokens_out ?? 0;
    const m = (n) => (n >= 1e6 ? `${(n / 1e6).toFixed(2)}M` : `${(n / 1e3).toFixed(1)}k`);
    return [
        { label: 'Active runs', value: o.active_runs ?? 0, sub: (o.active_projects ?? []).join(', ') || 'none right now', color: 'var(--info)' },
        { label: 'Waiting on you', value: o.waiting ?? 0, sub: o.waiting ? `approval gate · ${(o.waiting_projects ?? []).join(', ')}` : 'nothing to approve', color: 'var(--amber)' },
        { label: 'Tokens today', value: m(tin + tout), sub: `in ${m(tin)} · out ${m(tout)}`, color: 'var(--text)' },
        { label: 'API spend today', value: `$${(o.api_spend ?? 0).toFixed(2)}`, sub: 'Gemini + OpenAI keys · CLI logins not billed here', color: 'var(--text)' },
    ];
});

async function go(p, to) {
    await store.selectProject(p.id);
    router.push(to);
}

// Clicking a project card opens its dashboard; the buttons inside keep their own action.
function openDashboard(p, e) {
    if (e.target.closest('button, a, input, select, textarea')) return;
    router.push(`/projects/${p.id}`);
}
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <PageHeader title="Projects" sub="Each project is a local folder. Its memory lives in the folder's .aiw/ directory.">
            <template #actions>
                <button class="btn btn-p" type="button" @click="showOnboard = true">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>Onboard folder
                </button>
            </template>
        </PageHeader>

        <section aria-label="Today" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px">
            <div v-for="s in stats" :key="s.label" class="card" style="padding: 14px 16px">
                <div class="lbl">{{ s.label }}</div>
                <div :style="{ fontSize: '26px', fontWeight: 700, marginTop: '6px', color: s.color }">{{ s.value }}</div>
                <div style="font-size: 12px; color: var(--muted); margin-top: 2px">{{ s.sub }}</div>
            </div>
        </section>

        <OnboardCard v-if="showOnboard || !projects.length" @done="showOnboard = false" @cancel="showOnboard = false" />

        <section aria-label="Projects" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 16px">
            <article v-for="p in cards" :key="p.id" class="card proj-card" :style="{ padding: '18px', display: 'flex', flexDirection: 'column', gap: '14px', borderColor: p.id === store.projectId ? 'var(--accent)' : 'var(--border)' }" @click="openDashboard(p, $event)">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px">
                    <div style="min-width: 0">
                        <h2 style="margin: 0; font-size: 16px; font-weight: 600"><RouterLink :to="`/projects/${p.id}`" class="proj-link">{{ p.name }}</RouterLink></h2>
                        <div class="mono" style="font-size: 12px; color: var(--muted); margin-top: 3px; overflow-wrap: anywhere">{{ p.path }}</div>
                    </div>
                    <span class="chip" :style="{ color: p.sColor, background: p.sBg, borderColor: 'transparent', fontWeight: 600 }"><span class="dot" :style="{ background: p.sColor }" />{{ p.sLabel }}</span>
                </div>
                <div style="display: flex; flex-wrap: wrap; gap: 6px">
                    <span v-for="t in p.stack" :key="t" class="chip">{{ t }}</span>
                    <span class="chip">{{ p.kind }}</span>
                    <span v-if="p.environment" class="chip" style="color: var(--green)" :title="`Database ${p.environment.driver}${p.environment.host ? ` on ${p.environment.host}:${p.environment.port}` : ''}${p.environment.app_port ? `, app on port ${p.environment.app_port}` : ''}`"><span class="dot" style="background: var(--green)" />Docker connected</span>
                </div>
                <div style="display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; border-top: 1px solid var(--border); padding-top: 12px">
                    <div><div class="lbl">Memory</div><div style="font-weight: 600; margin-top: 2px">{{ p.memory_files }} files</div></div>
                    <div><div class="lbl">Runs</div><div style="font-weight: 600; margin-top: 2px">{{ p.runs_count ?? 0 }}</div></div>
                    <div><div class="lbl">Last run</div><div style="font-weight: 600; margin-top: 2px">{{ p.last }}</div></div>
                </div>
                <div style="display: flex; gap: 8px; flex-wrap: wrap">
                    <button class="btn" type="button" style="flex: 1 1 120px" @click="go(p, '/workflow')">Open workflow</button>
                    <button class="btn" type="button" style="flex: 1 1 120px" @click="go(p, '/')">New request</button>
                    <button class="btn" type="button" style="flex: 1 1 90px" @click="go(p, '/memory')">Memory</button>
                    <button class="btn" type="button" style="flex: 1 1 120px" @click="envFor = p">Docker &amp; DB</button>
                </div>
            </article>
        </section>
        <EnvironmentCard v-if="envFor" :project="envFor" @saved="store.loadProjects()" @close="envFor = null" />
    </main>
</template>

<style scoped>
.proj-card { cursor: pointer; transition: border-color 0.15s; }
.proj-card:hover { border-color: color-mix(in srgb, var(--accent) 60%, var(--border)) !important; }
.proj-card .btn { cursor: pointer; }
.proj-link { color: inherit; text-decoration: none; }
.proj-link:hover, .proj-link:focus-visible { color: var(--accent); text-decoration: underline; }
</style>
