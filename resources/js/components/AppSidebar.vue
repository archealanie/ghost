<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';
import { STEP_LABELS } from '../lib/agents';
import { markTopLevel } from '../lib/nav';

const store = useDashboardStore();
const { project, approvals, isBusy, engineList, connected, running, currentRequest } = storeToRefs(store);
const route = useRoute();

// "Running now": every request in flight, in any project, each with its own Stop.
const stopping = ref({});
const stopError = ref('');
const STATUS_TEXT = { queued: 'queued', running: 'running', paused: 'paused', needs_approval: 'waiting on you' };
const runningItems = computed(() =>
    running.value.map((r) => ({
        ...r,
        where: `${r.project?.name ?? 'project'} · ${STEP_LABELS[r.current_step] ?? r.current_step ?? 'starting'} · ${STATUS_TEXT[r.status] ?? r.status}`,
        color: r.status === 'needs_approval' ? 'var(--amber)' : r.status === 'paused' ? 'var(--muted)' : 'var(--info)',
    })),
);
async function stop(r) {
    if (!confirm(`Stop "${r.title}" in ${r.project?.name ?? 'this project'}?\n\nThe agent and anything it started get Ctrl+C, then are ended. Nothing else starts. Files stay as they are on disk; Ghost runs no git.`)) return;
    stopping.value = { ...stopping.value, [r.id]: true };
    stopError.value = '';
    try {
        await store.stopRequest(r.id);
    } catch (e) {
        stopError.value = e.message;
    } finally {
        stopping.value = { ...stopping.value, [r.id]: false };
    }
}
const stoppingAll = ref(false);
async function stopAll() {
    const n = running.value.length;
    if (!confirm(`Stop all ${n} running request${n === 1 ? '' : 's'}?\n\nEvery agent and anything it started gets Ctrl+C, then is ended. Nothing else starts. Files stay as they are on disk.`)) return;
    stoppingAll.value = true;
    stopError.value = '';
    try {
        await store.stopAll();
    } catch (e) {
        stopError.value = e.message;
    } finally {
        stoppingAll.value = false;
    }
}
let poll = null;
onMounted(() => {
    store.loadRunning();
    poll = setInterval(() => store.loadRunning(), 5000);
});
onBeforeUnmount(() => clearInterval(poll));
// The open project's request changed state (realtime): refresh the list right away.
watch(() => currentRequest.value?.status, () => store.loadRunning());

const NAV = [
    { to: '/', label: 'Organization', d: 'M12 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6M5 21a2 2 0 1 0 0-4 2 2 0 0 0 0 4M19 21a2 2 0 1 0 0-4 2 2 0 0 0 0 4M12 9v4M12 13l-6 4M12 13l6 4', live: true },
    { to: '/projects', label: 'Projects', d: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z' },
    { to: '/workflow', label: 'Workflow', d: 'M4 5h5v5H4zM15 14h5v5h-5zM9 7.5h3a2 2 0 0 1 2 2V14', badge: true },
    { to: '/activity', label: 'Live activity', d: 'M3 12h4l3-7 4 14 3-7h4' },
    { to: '/runs', label: 'Runs', d: 'M4 6h16M4 12h16M4 18h10' },
    { group: 'Setup', to: '/agents', label: 'Agents', d: 'M16 19v-1a4 4 0 0 0-8 0v1M12 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6M20 19v-1a3 3 0 0 0-2-2.8M17 5.3a3 3 0 0 1 0 5.4' },
    { to: '/tuning', label: 'Tuning', d: 'M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1M15 4v4M9 10v4M17 16v4' },
    { to: '/engines', label: 'Engines', d: 'M9 3v3M15 3v3M9 18v3M15 18v3M3 9h3M3 15h3M18 9h3M18 15h3M6 6h12v12H6zM10 10h4v4h-4z', warn: true },
    { to: '/memory', label: 'Memory', d: 'M6 3h9l3 3v15H6zM9 10h6M9 14h6M9 18h4' },
    { to: '/settings', label: 'Settings', d: 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z' },
];

// CLI engines that are switched on but signed out: agent runs on them fail until you sign in.
const needsSignIn = computed(() => engineList.value.filter((e) => e.enabled && e.login && e.login.logged_in === false).length);

const items = computed(() =>
    NAV.map((n) => {
        // A project's dashboard sits under Projects: you open it by clicking the project.
        const on = route.path === n.to || (n.to === '/projects' && route.name === 'project-dashboard');
        return {
            ...n,
            on,
            showLive: n.live && isBusy.value,
            showBadge: n.badge && approvals.value.length > 0,
            showWarn: n.warn && needsSignIn.value > 0,
        };
    }),
);

const engines = computed(() =>
    engineList.value.length
        ? engineList.value
        : [
              { key: 'claude', label: 'Claude', auth: 'CLI login', available: true },
              { key: 'codex', label: 'Codex', auth: 'ChatGPT login', available: true },
              { key: 'gemini', label: 'Gemini', auth: 'API key', available: false },
              { key: 'openai', label: 'OpenAI', auth: 'API key', available: false },
          ],
);
const engineDot = (e) =>
    !(e.enabled ?? e.available) ? 'var(--muted)' : (e.health && !e.health.ok) || e.login?.logged_in === false ? 'var(--amber)' : 'var(--green)';
const engineTitle = (e) =>
    !(e.enabled ?? e.available) ? 'Not configured: set its API key in .env' : e.login?.logged_in === false ? 'Not signed in: open Engines to sign in' : '';
</script>

<template>
    <nav aria-label="Main" class="side" style="box-sizing: border-box; width: 100%; min-height: 100vh; height: 100%; padding: 20px 14px; display: flex; flex-direction: column; gap: 22px; background: var(--panel); border-right: 1px solid var(--border); color: var(--text); font-size: 14px">
        <div style="display: flex; align-items: center; gap: 10px; padding: 0 6px">
            <svg width="30" height="30" viewBox="0 0 30 30" aria-hidden="true">
                <rect x="1" y="1" width="28" height="28" rx="8" fill="var(--accent)" />
                <path d="M9 22v-9a6 6 0 0 1 12 0v9l-2-1.6-2 1.6-2-1.6-2 1.6-2-1.6z" fill="var(--accentText)" />
                <circle cx="13" cy="13.5" r="1.3" fill="var(--accent)" /><circle cx="17" cy="13.5" r="1.3" fill="var(--accent)" />
            </svg>
            <div>
                <div style="font-weight: 700; font-size: 15px">Ghost</div>
                <div style="font-size: 12px; color: var(--muted)">local · your AI workforce</div>
            </div>
        </div>

        <RouterLink to="/projects" @click="markTopLevel" style="display: block; text-decoration: none; color: inherit; background: var(--panel2); border: 1px solid var(--border); border-radius: 10px; padding: 10px 12px">
            <div class="lbl">Current project</div>
            <div style="font-weight: 600; margin-top: 4px">{{ project?.name ?? 'No project yet' }}</div>
            <div class="mono" style="font-size: 11px; color: var(--muted); margin-top: 2px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">
                {{ project?.path ?? 'Onboard a folder to start' }}
            </div>
        </RouterLink>

        <div style="display: flex; flex-direction: column; gap: 2px">
            <template v-for="item in items" :key="item.label">
            <div v-if="item.group" class="lbl" style="padding: 14px 10px 4px">{{ item.group }}</div>
            <RouterLink
                :to="item.to"
                @click="markTopLevel"
                :aria-current="item.on ? 'page' : undefined"
                :style="{
                    display: 'flex', alignItems: 'center', gap: '10px', minHeight: '40px', padding: '0 10px', borderRadius: '8px', textDecoration: 'none',
                    color: item.on ? 'var(--text)' : 'var(--muted)', background: item.on ? 'var(--panel2)' : 'transparent', fontWeight: item.on ? 600 : 500,
                }"
            >
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="item.d" /></svg>
                <span style="flex-grow: 1">{{ item.label }}</span>
                <span v-if="item.showLive" style="font-size: 11px; font-weight: 600; color: var(--info); display: inline-flex; align-items: center; gap: 5px">
                    <span style="width: 7px; height: 7px; border-radius: 50%; background: var(--info)" />live
                </span>
                <span v-if="item.showWarn" :title="`${needsSignIn} engine(s) not signed in`" style="font-size: 11px; font-weight: 700; color: var(--accentText); background: var(--amber); border-radius: 999px; padding: 1px 7px">sign in</span>
                <span v-if="item.showBadge" style="font-size: 11px; font-weight: 700; color: var(--accentText); background: var(--amber); border-radius: 999px; padding: 1px 7px">{{ approvals.length }}</span>
            </RouterLink>
            </template>
        </div>

        <div style="flex-grow: 1" />

        <section v-if="runningItems.length" aria-label="Running now" style="display: flex; flex-direction: column; gap: 8px; padding: 10px; border: 1px solid color-mix(in srgb, var(--info) 40%, var(--border)); border-radius: 10px; background: color-mix(in srgb, var(--info) 6%, var(--panel))">
            <div class="lbl" style="display: flex; align-items: center; gap: 6px">
                <span class="dot" style="background: var(--info)" />Running now · {{ runningItems.length }}
                <span style="flex-grow: 1" />
                <button type="button" class="btn" :disabled="stoppingAll" aria-label="Stop all running requests" @click="stopAll" style="min-height: 26px; padding: 0 8px; font-size: 11px; color: var(--red); border-color: color-mix(in srgb, var(--red) 50%, var(--border)); text-transform: none; letter-spacing: 0">{{ stoppingAll ? 'Stopping…' : 'Stop all' }}</button>
            </div>
            <div v-for="r in runningItems" :key="r.id" style="display: flex; align-items: center; gap: 8px">
                <div style="flex: 1 1 auto; min-width: 0">
                    <div style="font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis" :title="r.title">{{ r.title }}</div>
                    <div style="font-size: 11px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis" :style="{ color: r.color }">{{ r.where }}</div>
                </div>
                <button type="button" class="btn" :disabled="stopping[r.id]" :aria-label="`Stop ${r.title}`" style="min-height: 30px; padding: 0 10px; color: var(--red); flex: none" @click="stop(r)">{{ stopping[r.id] ? 'Stopping…' : 'Stop' }}</button>
            </div>
            <p v-if="stopError" style="margin: 0; font-size: 12px; color: var(--red)">{{ stopError }}</p>
        </section>

        <div style="display: flex; flex-direction: column; gap: 8px; padding: 0 6px">
            <div class="lbl">Engines</div>
            <RouterLink v-for="e in engines" :key="e.key" to="/engines" @click="markTopLevel" style="display: flex; align-items: center; gap: 8px; font-size: 13px; color: inherit; text-decoration: none" :title="engineTitle(e)">
                <span style="width: 8px; height: 8px; border-radius: 50%" :style="{ background: engineDot(e) }" />
                <span style="flex-grow: 1">{{ e.label }}</span>
                <span style="font-size: 11px; color: var(--muted)">{{ e.login?.logged_in === false ? 'signed out' : e.auth }}</span>
            </RouterLink>
            <div style="display: flex; align-items: center; gap: 8px; font-size: 12px; color: var(--muted); border-top: 1px solid var(--border); padding-top: 10px; margin-top: 4px">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="7" width="18" height="12" rx="2" /><path d="M7 7V5h10v2" /></svg>
                {{ connected ? 'realtime connected' : 'realtime offline' }}
            </div>
        </div>
    </nav>
</template>
