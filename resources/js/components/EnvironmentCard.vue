<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import CopyButton from './CopyButton.vue';
import { api } from '../lib/api';
import { useDashboardStore } from '../stores/dashboard';

// Two uses:
// - gate (approval): after DevOps scaffolds, you start the project's Docker stack (Ghost never runs
//   Docker), connect its database, and say whether you will commit through Ghost's suggestions.
// - project: connect or change an existing project's stack any time (Projects page).
const props = defineProps({
    approval: { type: Object, default: null },
    decide: { type: Function, default: null },
    project: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);

const store = useDashboardStore();
const gate = computed(() => !!props.approval);
const loaded = ref(null); // project mode: { saved, suggested } from the API
const p = computed(() => (gate.value ? props.approval.payload ?? {} : loaded.value?.suggested ?? {}));
const saved = computed(() => loaded.value?.saved ?? null);
const conn = reactive({ driver: 'mysql', host: '', port: null, database: '', username: '', password: '', app_port: null, ...(p.value.connection ?? {}) });
const commit = ref(p.value.commit ?? true);
const projectId = computed(() => props.project?.id ?? store.project?.id);

onMounted(async () => {
    if (gate.value) return;
    try {
        loaded.value = await api.get(`/projects/${projectId.value}/environment`);
        // Saved values win; the password is never sent back, so it stays empty (empty keeps the saved one).
        Object.assign(conn, loaded.value.suggested?.connection ?? {}, loaded.value.saved ?? {}, loaded.value.saved ? { password: '' } : {});
        test.value = null;
    } catch (e) {
        error.value = e.message;
    }
});
const feedback = ref('');
const busy = ref(false);
const error = ref('');
const test = ref(null); // { ok, message } from "Test connection"
const server = computed(() => !['sqlite', 'none'].includes(conn.driver));
const DRIVERS = [
    ['mysql', 'MySQL'],
    ['mariadb', 'MariaDB'],
    ['pgsql', 'PostgreSQL'],
    ['sqlite', 'SQLite (no server)'],
    ['none', 'No database (app only)'],
];

watch(conn, () => (test.value = null)); // a changed field needs a new test

const connection = () => ({ ...conn, port: conn.port ? Number(conn.port) : null, app_port: conn.app_port ? Number(conn.app_port) : null });

// Project mode: save (checked by the server first) or forget the connection.
async function saveProject(forget = false) {
    busy.value = true;
    error.value = '';
    try {
        const project = forget ? await api.delete(`/projects/${projectId.value}/environment`) : await api.put(`/projects/${projectId.value}/environment`, { connection: connection() });
        emit('saved', project);
        emit('close');
    } catch (e) {
        error.value = e.message;
        if (!forget) test.value = { ok: false, message: e.message };
    } finally {
        busy.value = false;
    }
}

async function testConnection() {
    busy.value = true;
    error.value = '';
    try {
        test.value = await api.post(`/projects/${projectId.value}/environment/check`, { connection: connection() });
    } catch (e) {
        test.value = { ok: false, message: e.message };
    } finally {
        busy.value = false;
    }
}

function askDevOps() {
    feedback.value = `The compose file does not publish the database port on my machine, so Ghost cannot reach the database. Publish it on a free host port through a .env variable (not ${(p.value.reserved_ports ?? []).join(', ')}).`;
}

async function submit(kind) {
    if (kind === 'back' && !feedback.value.trim()) {
        error.value = 'Tell DevOps what went wrong.';
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        const extra = { commit: commit.value, ...(kind === 'connect' ? { connection: connection() } : {}) };
        await props.decide({ approved: kind === 'connect', feedback: kind === 'back' ? feedback.value.trim() : null, extra });
    } catch (e) {
        error.value = e.message;
        if (kind === 'connect') test.value = { ok: false, message: e.message };
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div role="dialog" aria-modal="true" aria-label="Set up Docker and the database" style="position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent)" @click.self="emit('close')">
        <div class="card" style="width: 100%; max-width: 780px; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45)">
            <header style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--border)">
                <div>
                    <div class="lbl" :style="{ color: gate ? 'var(--amber)' : 'var(--muted)' }">{{ gate ? 'Gate · environment' : `Project · ${project?.name ?? store.project?.name ?? ''}` }}</div>
                    <h2 style="margin: 2px 0 0; font-size: 16px">{{ gate ? 'Set up Docker and the database' : 'Docker and database' }}</h2>
                    <div style="font-size: 12px; color: var(--muted); margin-top: 4px">DevOps starts the stack when Ghost may run Docker; otherwise start it yourself. Then connect its database and app so the developers and QA can use them.</div>
                    <div v-if="saved" style="font-size: 12px; color: var(--green); margin-top: 4px">Connected: {{ saved.driver }}{{ saved.host ? ` on ${saved.host}:${saved.port}` : '' }}{{ saved.app_port ? ` · app on port ${saved.app_port}` : '' }}</div>
                </div>
                <button type="button" class="btn" aria-label="Close" style="min-height: 32px" @click="emit('close')">Close</button>
            </header>

            <div style="flex: 1 1 auto; min-height: 0; overflow: auto; padding: 16px 18px; display: flex; flex-direction: column; gap: 18px">
                <section style="display: flex; flex-direction: column; gap: 6px">
                    <div style="display: flex; justify-content: space-between; align-items: center">
                        <div class="lbl">1 · Start the stack (in your terminal)</div>
                        <CopyButton :text="p.commands ?? ''" label="Copy commands" />
                    </div>
                    <pre class="mono" style="margin: 0; padding: 10px 12px; border-radius: 8px; background: var(--code); font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere">{{ p.commands }}</pre>
                    <p v-if="p.reserved_ports?.length" style="margin: 0; font-size: 12px; color: var(--muted)">Ghost uses ports <span class="mono">{{ p.reserved_ports.join(', ') }}</span>. The project must publish on others.</p>
                    <div v-if="server && !p.published" role="note" style="display: flex; gap: 10px; align-items: center; justify-content: space-between; padding: 8px 10px; border-radius: 8px; border: 1px solid color-mix(in srgb, var(--amber) 45%, var(--border)); font-size: 12.5px">
                        <span>{{ p.compose ? `${p.compose} does not publish the database port` : 'No compose file found' }}, so Ghost cannot reach the database yet.</span>
                        <button v-if="p.compose && gate" class="btn" type="button" style="min-height: 30px; flex: none" @click="askDevOps">Ask DevOps to fix</button>
                    </div>
                </section>

                <section style="display: flex; flex-direction: column; gap: 8px">
                    <div class="lbl">2 · Connect the database and the app</div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px">
                        <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Driver
                            <select v-model="conn.driver"><option v-for="[v, l] in DRIVERS" :key="v" :value="v">{{ l }}</option></select>
                        </label>
                        <template v-if="server">
                            <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Host
                                <input v-model.trim="conn.host" class="mono" autocomplete="off" />
                            </label>
                            <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Port (on your machine)
                                <input v-model="conn.port" class="mono" type="number" min="1" max="65535" />
                            </label>
                            <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Database
                                <input v-model.trim="conn.database" class="mono" autocomplete="off" />
                            </label>
                            <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Username
                                <input v-model.trim="conn.username" class="mono" autocomplete="off" />
                            </label>
                            <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Password
                                <input v-model="conn.password" class="mono" type="password" autocomplete="new-password" :placeholder="saved ? 'unchanged' : ''" />
                            </label>
                        </template>
                        <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">App port (the one you open in the browser)
                            <input v-model="conn.app_port" class="mono" type="number" min="1" max="65535" placeholder="optional, e.g. 8090" />
                        </label>
                    </div>
                    <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap">
                        <button class="btn" type="button" :disabled="busy" @click="testConnection">Test connection</button>
                        <span v-if="test" role="status" :style="{ fontSize: '13px', color: test.ok ? 'var(--green)' : 'var(--red)' }">{{ test.message }}</span>
                    </div>
                    <p style="margin: 0; font-size: 12px; color: var(--muted)">Agents get this host and port, so the project's <span class="mono">.env</span> can never point them at Ghost's own database. Tests keep their own settings. With the app port, QA tests the running app and notices when it still serves an old build.</p>
                </section>

                <fieldset v-if="gate" style="border: 0; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px">
                    <legend class="lbl" style="padding: 0; margin-bottom: 6px">3 · Will you commit this?</legend>
                    <label style="display: flex; gap: 8px; align-items: center; font-size: 13px; cursor: pointer"><input v-model="commit" type="radio" :value="true" style="width: 16px; height: 16px; padding: 0" />Yes: suggest branch, commit and PR text at the end</label>
                    <label style="display: flex; gap: 8px; align-items: center; font-size: 13px; cursor: pointer"><input v-model="commit" type="radio" :value="false" style="width: 16px; height: 16px; padding: 0" />No: I handle git my own way, skip the suggestions</label>
                </fieldset>

                <details v-if="gate">
                    <summary style="cursor: pointer; font-size: 13px; color: var(--muted)">DevOps notes</summary>
                    <pre class="mono" style="margin: 8px 0 0; padding: 10px 12px; border-radius: 8px; background: var(--code); font-size: 12px; white-space: pre-wrap; max-height: 260px; overflow: auto">{{ approval.details }}</pre>
                </details>
            </div>

            <footer v-if="!gate" style="display: flex; gap: 8px; align-items: center; justify-content: space-between; flex-wrap: wrap; padding: 14px 18px; border-top: 1px solid var(--border)">
                <button v-if="saved" class="btn" type="button" :disabled="busy" @click="saveProject(true)">Disconnect</button>
                <span v-else />
                <p v-if="error" role="alert" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
                <div style="display: flex; gap: 8px">
                    <button class="btn" type="button" :disabled="busy" @click="emit('close')">Cancel</button>
                    <button class="btn btn-p" type="button" :disabled="busy" @click="saveProject()">Check and save</button>
                </div>
            </footer>
            <footer v-else style="display: flex; flex-direction: column; gap: 10px; padding: 14px 18px; border-top: 1px solid var(--border)">
                <label for="env-feedback" class="sr-only">What went wrong</label>
                <textarea id="env-feedback" v-model="feedback" rows="2" placeholder="Docker or migrations failed? Paste the error for DevOps…" />
                <p v-if="error" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
                <div style="display: flex; gap: 8px; justify-content: flex-end; flex-wrap: wrap">
                    <button class="btn" type="button" :disabled="busy || !feedback.trim()" @click="submit('back')">Send back to DevOps</button>
                    <button class="btn" type="button" :disabled="busy" title="Continue without a database: agents use the test settings only" @click="submit('skip')">Skip for now</button>
                    <button class="btn btn-p" type="button" :disabled="busy" @click="submit('connect')">Connect and continue</button>
                </div>
            </footer>
        </div>
    </div>
</template>
