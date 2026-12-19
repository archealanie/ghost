<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import PageHeader from '../components/PageHeader.vue';
import DocTemplates from '../components/DocTemplates.vue';
import { useDashboardStore } from '../stores/dashboard';
import { api } from '../lib/api';
import { ago } from '../lib/format';

const store = useDashboardStore();
const files = ref([]);
const learnings = ref([]);
const openPath = ref('project-context.md');
const content = ref('');
const q = ref('');
const editing = ref(false);
const draft = ref('');
const error = ref('');
const saving = ref(false);

const ORDER = ['project-context.md', 'architecture.md', 'standards.md', 'learnings.md', 'README.md', 'config.yaml'];
const LABELS = { adr: 'adr/', runs: 'runs/', index: 'index/', workflows: 'workflows/' };

const pending = computed(() => learnings.value.filter((l) => l.status === 'pending'));

const tree = computed(() => {
    const needle = q.value.toLowerCase();
    const visible = files.value.filter((f) => !f.path.startsWith('.') && (!needle || f.path.toLowerCase().includes(needle)));
    const core = visible.filter((f) => f.group === 'core').sort((a, b) => (ORDER.indexOf(a.path) + 1 || 99) - (ORDER.indexOf(b.path) + 1 || 99));
    const out = core.map((f) => row(f, 0));
    for (const group of ['adr', 'runs', 'index', 'workflows']) {
        const items = visible.filter((f) => f.group === group);
        if (!items.length) continue;
        out.push({ key: group, isDir: true, name: LABELS[group], indent: '8px' });
        // Newest runs first.
        const sorted = group === 'runs' ? [...items].sort((a, b) => b.path.localeCompare(a.path, undefined, { numeric: true })) : items;
        for (const f of sorted.slice(0, 60)) out.push(row(f, 1));
    }
    return out;
});

function row(f, depth) {
    const on = openPath.value === f.path;
    return {
        key: f.path,
        isDir: false,
        name: depth ? f.path.split('/').slice(1).join('/') : f.path,
        path: f.path,
        indent: `${8 + depth * 16}px`,
        meta: ago(f.updated_at),
        bg: on ? 'var(--panel2)' : 'transparent',
        color: on ? 'var(--text)' : 'var(--muted)',
        cur: on ? 'page' : undefined,
    };
}

const current = computed(() => files.value.find((f) => f.path === openPath.value));
const by = computed(() => {
    const p = openPath.value;
    if (p.startsWith('adr/')) return 'Architect · architecture decision record';
    if (p.startsWith('runs/')) return `Handoff file from run ${p.split('/')[1]}`;
    if (p.startsWith('index/')) return 'Generated on onboarding · structure map and symbol index';
    if (p === 'learnings.md') return 'Only lessons you approved';
    if (p === 'config.yaml') return 'Routing policy per agent (optional)';
    return 'Read by every agent before a step';
});
const body = computed(() => content.value.replace(/^---\n[\s\S]*?\n---\n+/, ''));
const obsidian = computed(() => (store.project ? `obsidian://open?path=${encodeURIComponent(`${store.project.path}/.aiw`)}` : '#'));

async function load() {
    if (!store.projectId) return;
    const data = await api.get(`/projects/${store.projectId}/memory`).catch(() => ({ files: [], learnings: [] }));
    files.value = data.files;
    learnings.value = data.learnings;
    if (!files.value.find((f) => f.path === openPath.value)) openPath.value = files.value[0]?.path ?? '';
    await open(openPath.value);
}

async function open(path) {
    editing.value = false;
    openPath.value = path;
    if (!path) return (content.value = '');
    const data = await api.get(`/projects/${store.projectId}/memory/file?path=${encodeURIComponent(path)}`).catch(() => ({ content: '' }));
    content.value = data.content;
}

async function save() {
    saving.value = true;
    error.value = '';
    try {
        await api.put(`/projects/${store.projectId}/memory/file`, { path: openPath.value, content: draft.value });
        content.value = draft.value;
        editing.value = false;
    } catch (e) {
        error.value = e.message;
    } finally {
        saving.value = false;
    }
}

async function decide(l, approved) {
    await api.post(`/learnings/${l.id}/decision`, { approved });
    await load();
}

watch(() => store.projectId, load);
onMounted(async () => {
    if (!store.project) await store.load();
    await load();
});
</script>

<template>
    <main style="flex: 999 1 560px; min-width: 0; padding: 28px 32px 40px; box-sizing: border-box; display: flex; flex-direction: column; gap: 24px">
        <PageHeader title="Memory" :sub="`Plain markdown in ${store.project ? `${store.project.path}/.aiw/` : '.aiw/'}. Agents read it at the start of every stage.`">
            <template #actions><a class="btn" :href="obsidian">Open in Obsidian</a></template>
        </PageHeader>

        <section v-if="pending.length" class="card" aria-label="Pending learnings" style="padding: 16px 18px; display: flex; flex-direction: column; gap: 10px; border-color: var(--amber)">
            <div style="display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap">
                <div style="font-weight: 600">Agents proposed {{ pending.length }} new learnings</div>
                <span style="font-size: 12px; color: var(--muted)">Nothing is added to memory until you approve it</span>
            </div>
            <div v-for="l in pending" :key="l.id" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap; background: var(--panel2); border-radius: 10px; padding: 10px 12px">
                <div style="flex: 1 1 360px; min-width: 0">
                    <div style="font-size: 13px">{{ l.text }}</div>
                    <div style="font-size: 12px; color: var(--muted); margin-top: 2px">Proposed by Tech Writer · from “{{ l.request }}”</div>
                </div>
                <div style="display: flex; gap: 6px"><button class="btn" type="button" @click="decide(l, false)">Reject</button><button class="btn btn-p" type="button" @click="decide(l, true)">Approve</button></div>
            </div>
        </section>

        <DocTemplates :project="store.project" />

        <div v-if="!store.project" class="card" style="padding: 18px; color: var(--muted)">Onboard a project first; its memory appears here.</div>

        <div v-else style="display: flex; flex-wrap: wrap; gap: 20px; align-items: flex-start">
            <nav class="card" aria-label="Memory files" style="flex: 1 1 280px; min-width: 0; padding: 12px; display: flex; flex-direction: column; gap: 8px">
                <label for="q" class="sr-only">Search memory</label>
                <input id="q" v-model="q" placeholder="Search .aiw/" style="width: 100%" />
                <div class="aiw-scroll" style="display: flex; flex-direction: column; gap: 1px; max-height: 640px; overflow-y: auto">
                    <template v-for="f in tree" :key="f.key">
                        <div v-if="f.isDir" class="mono" :style="{ fontSize: '12px', color: 'var(--muted)', padding: '8px 8px 4px', paddingLeft: f.indent }">{{ f.name }}</div>
                        <button
                            v-else
                            type="button"
                            class="mono"
                            :aria-current="f.cur"
                            :style="{ fontSize: '12px', textAlign: 'left', cursor: 'pointer', minHeight: '32px', border: 0, borderRadius: '6px', padding: '0 8px', paddingLeft: f.indent, background: f.bg, color: f.color, display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px' }"
                            @click="open(f.path)"
                        >
                            <span style="overflow-wrap: anywhere">{{ f.name }}</span><span style="font-family: Inter, sans-serif; font-size: 11px; color: var(--muted); white-space: nowrap">{{ f.meta }}</span>
                        </button>
                    </template>
                    <div v-if="!tree.length" style="font-size: 12px; color: var(--muted); padding: 8px">No files match.</div>
                </div>
            </nav>

            <article class="card" aria-label="File preview" style="flex: 999 1 560px; min-width: 0; display: flex; flex-direction: column">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 12px 16px; border-bottom: 1px solid var(--border)">
                    <div style="min-width: 0">
                        <div class="mono" style="font-weight: 500; overflow-wrap: anywhere">.aiw/{{ openPath }}</div>
                        <div style="font-size: 12px; color: var(--muted)">{{ by }}{{ current ? ` · updated ${ago(current.updated_at)}` : '' }}</div>
                    </div>
                    <div style="display: flex; gap: 6px">
                        <template v-if="editing">
                            <button class="btn" type="button" @click="editing = false">Cancel</button>
                            <button class="btn btn-p" type="button" :disabled="saving" @click="save">Save</button>
                        </template>
                        <button v-else class="btn" type="button" :disabled="!openPath" @click="draft = content; editing = true">Edit</button>
                    </div>
                </div>
                <p v-if="error" style="margin: 12px 16px 0; color: var(--red); font-size: 13px">{{ error }}</p>
                <textarea v-if="editing" v-model="draft" class="mono" aria-label="File content" style="margin: 16px; min-height: 480px; resize: vertical; font-size: 12.5px; line-height: 1.6" />
                <div v-else style="padding: 20px 24px; font-size: 14px; line-height: 1.65; white-space: pre-wrap; overflow-wrap: anywhere">{{ body || 'Empty file.' }}</div>
            </article>
        </div>
    </main>
</template>
