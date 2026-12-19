<script setup>
import { computed, ref, watch } from 'vue';
import { api } from '../lib/api';
import { ago } from '../lib/format';
import { useDashboardStore } from '../stores/dashboard';

// Templates the agents follow. Documents (BRD, FSD, DFS...) shape the steps that write documents;
// UI designs (a style guide plus screenshots or mockups) shape frontend work and review.
// Either is also used when a request names its code.
const props = defineProps({ project: { type: Object, default: null } });
const store = useDashboardStore();

// Saved UI designs are optional: one applies to a project only when chosen here or at the new-project question.
const designs = computed(() => list.value.filter((t) => t.kind === 'design'));
const uiChoice = computed(() => props.project?.ui_template ?? '');
async function setUiChoice(v) {
    error.value = '';
    try {
        await store.updateProject(props.project.id, { ui_template: v || null });
    } catch (e) {
        error.value = e.message;
    }
}

const list = ref([]);
const steps = ref({});
const designTargets = ref({});
const uploading = ref(0);
const imageInput = ref(null);
const KINDS = { document: 'Document', design: 'UI design' };
const error = ref('');
const form = ref(null); // the template being added or edited
const busy = ref(false);
const importing = ref(false);
const fileInput = ref(null);
const confirmDelete = ref(null);

async function load() {
    try {
        const res = await api.raw(`/templates${props.project ? `?project_id=${props.project.id}` : ''}`);
        list.value = res.data;
        steps.value = res.steps;
        designTargets.value = res.design_targets ?? {};
    } catch (e) {
        error.value = e.message;
    }
}
watch(() => props.project?.id, load, { immediate: true });

// A project's own template replaces a shared one with the same code.
const rows = computed(() =>
    list.value.map((t) => ({
        ...t,
        scope: t.project_id ? 'This project' : 'All projects',
        overridden: !t.project_id && list.value.some((o) => o.project_id && o.code === t.code),
        uses: (t.use_for ?? []).map((s) => ((t.kind === 'design' ? designTargets.value : steps.value)[s] ?? s).split(' (')[0]),
    })),
);

const targets = computed(() => (form.value?.kind === 'design' ? designTargets.value : steps.value));
function setKind(k) {
    if (form.value.kind === k) return;
    form.value.kind = k;
    form.value.use_for = k === 'design' ? ['frontend', 'review'] : [];
}
const imageUrl = (name) => `/api/templates/images/${name}`;

function add(kind = 'document') {
    form.value = { id: null, kind, code: '', name: '', scope: props.project ? 'project' : 'all', use_for: kind === 'design' ? ['frontend', 'review'] : [], body: '', images: [], source: null };
    error.value = '';
}
function edit(t) {
    form.value = { id: t.id, kind: t.kind ?? 'document', code: t.code, name: t.name, scope: t.project_id ? 'project' : 'all', use_for: [...(t.use_for ?? [])], body: t.body, images: [...(t.images ?? [])], source: t.source };
    error.value = '';
}

async function importFile(file) {
    if (!file) return;
    importing.value = true;
    error.value = '';
    try {
        const fd = new FormData();
        fd.append('file', file);
        const r = await api.upload('/templates/import', fd);
        const f = form.value;
        f.body = r.body;
        f.source = r.source;
        if (!f.name) f.name = r.name;
        if (!f.code) f.code = (r.name.match(/\b[A-Z]{2,6}\b/)?.[0] ?? '').toUpperCase();
    } catch (e) {
        error.value = e.message;
    } finally {
        importing.value = false;
    }
}

async function addImages(files) {
    const list = [...(files ?? [])].filter((f) => f.type.startsWith('image/'));
    for (const file of list) {
        if (form.value.images.length >= 12) {
            error.value = 'Up to 12 images per template.';
            break;
        }
        uploading.value++;
        try {
            const fd = new FormData();
            fd.append('image', file);
            form.value.images.push((await api.upload('/templates/images', fd)).name);
        } catch (e) {
            error.value = e.message;
        } finally {
            uploading.value--;
        }
    }
}
function onPaste(e) {
    if (form.value?.kind !== 'design') return;
    const files = [...(e.clipboardData?.files ?? [])].filter((f) => f.type.startsWith('image/'));
    if (files.length) {
        e.preventDefault();
        addImages(files);
    }
}

async function save() {
    const f = form.value;
    busy.value = true;
    error.value = '';
    try {
        const body = { kind: f.kind, code: f.code.trim(), name: f.name.trim(), use_for: f.use_for, body: f.body.trim() || null, images: f.images, source: f.source, project_id: f.scope === 'project' ? props.project?.id : null };
        if (f.id) await api.put(`/templates/${f.id}`, body);
        else await api.post('/templates', body);
        form.value = null;
        await load();
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}

async function remove(t) {
    if (confirmDelete.value !== t.id) {
        confirmDelete.value = t.id;
        return;
    }
    confirmDelete.value = null;
    try {
        await api.delete(`/templates/${t.id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <section class="card" aria-label="Document templates" style="padding: 16px 18px; display: flex; flex-direction: column; gap: 12px">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap">
            <div style="min-width: 0; flex: 1 1 420px">
                <div style="font-weight: 600">Templates</div>
                <div style="font-size: 12px; color: var(--muted); margin-top: 2px">
                    Documents: your formats for BRD, FSD, DFS and the like, followed by the steps you tick. UI designs (optional): a style guide with screenshots or mockups. Ghost asks which one to use when a new project starts; a project uses none unless you choose one.
                    Name a template's code in a request ("write the FSD for checkout", "restyle with MOSAIC") and the right agents use it for that request.
                </div>
            </div>
            <div style="display: flex; gap: 8px">
                <button class="btn" type="button" @click="add('design')">Add UI design</button>
                <button class="btn btn-p" type="button" @click="add('document')">Add document template</button>
            </div>
        </div>

        <div v-if="project && designs.length" style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap; font-size: 13px; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border)">
            <label for="ui-choice" style="font-weight: 600">UI design for {{ project.name }}</label>
            <select id="ui-choice" :value="uiChoice" style="min-width: 220px" @change="setUiChoice($event.target.value)">
                <option value="">None (no saved template)</option>
                <option value="auto">Let Ghost decide</option>
                <option v-for="d in designs" :key="d.id" :value="d.code">{{ d.code }} · {{ d.name }}</option>
            </select>
            <span style="font-size: 12px; color: var(--muted)">{{ uiChoice === 'auto' ? 'The agents design the UI themselves.' : uiChoice ? 'Frontend work and reviews follow it.' : 'Agents follow the app\'s existing look.' }}</span>
        </div>

        <p v-if="error && !form" role="alert" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>

        <div v-if="!rows.length" style="font-size: 13px; color: var(--muted); background: var(--panel2); border-radius: 10px; padding: 12px 14px">No templates yet. Add a document template (type it, or upload a Word, Markdown or text file) or a UI design (a style guide and screenshots).</div>
        <ul v-else style="list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px">
            <li v-for="t in rows" :key="t.id" :style="{ display: 'flex', gap: '12px', alignItems: 'center', flexWrap: 'wrap', background: 'var(--panel2)', borderRadius: '10px', padding: '10px 12px', opacity: t.overridden ? 0.55 : 1 }">
                <span class="chip mono" style="font-weight: 600; min-width: 48px; justify-content: center">{{ t.code }}</span>
                <span class="chip" :style="{ fontSize: '11px', color: t.kind === 'design' ? 'var(--accent)' : 'var(--muted)' }">{{ KINDS[t.kind] ?? 'Document' }}{{ t.images?.length ? ` · ${t.images.length} image${t.images.length === 1 ? '' : 's'}` : '' }}</span>
                <div style="flex: 1 1 260px; min-width: 0">
                    <div style="font-size: 13px; font-weight: 600; overflow-wrap: anywhere">{{ t.name }}</div>
                    <div style="font-size: 12px; color: var(--muted)">
                        {{ t.scope }}{{ t.overridden ? ' · replaced by this project\'s own' : '' }} ·
                        {{ t.uses.length ? `used in ${t.uses.join(', ')}` : 'only when a request names it' }}
                        <template v-if="t.source"> · from <span class="mono">{{ t.source }}</span></template>
                        · updated {{ ago(t.updated_at) }}
                    </div>
                </div>
                <div style="display: flex; gap: 6px">
                    <button class="btn" type="button" style="min-height: 30px; padding: 0 12px; font-size: 12px" @click="edit(t)">Edit</button>
                    <button class="btn" type="button" style="min-height: 30px; padding: 0 12px; font-size: 12px; color: var(--red)" @click="remove(t)">{{ confirmDelete === t.id ? 'Click again to delete' : 'Delete' }}</button>
                </div>
            </li>
        </ul>

        <div v-if="form" role="dialog" aria-modal="true" :aria-label="form.id ? `Edit ${form.code}` : 'Add a template'" style="position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent)" @click.self="form = null">
            <form class="card" style="width: 100%; max-width: 820px; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45)" @submit.prevent="save" @paste="onPaste">
                <header style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--border)">
                    <div>
                        <div class="lbl">{{ form.kind === 'design' ? 'UI design template' : 'Document template' }}</div>
                        <h2 style="margin: 2px 0 0; font-size: 16px">{{ form.id ? `Edit ${form.code}` : form.kind === 'design' ? 'Add a UI design' : 'Add a document template' }}</h2>
                    </div>
                    <button type="button" class="btn" style="min-height: 32px" @click="form = null">Close</button>
                </header>

                <div style="flex: 1 1 auto; min-height: 0; overflow: auto; padding: 16px 18px; display: flex; flex-direction: column; gap: 14px">
                    <div role="group" aria-label="Template kind" style="display: inline-flex; align-self: flex-start; background: var(--panel2); border: 1px solid var(--border); border-radius: 8px; padding: 2px">
                        <button v-for="(l, k) in KINDS" :key="k" type="button" :aria-pressed="form.kind === k" :style="{ font: 'inherit', fontSize: '12px', fontWeight: 600, minHeight: '30px', padding: '0 14px', border: 0, borderRadius: '6px', cursor: 'pointer', background: form.kind === k ? 'var(--accent)' : 'transparent', color: form.kind === k ? 'var(--accentText)' : 'var(--muted)' }" @click="setKind(k)">{{ l }}</button>
                    </div>
                    <div style="display: grid; grid-template-columns: 140px minmax(0, 1fr) 200px; gap: 12px">
                        <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Code
                            <input v-model="form.code" class="mono" required maxlength="20" :placeholder="form.kind === 'design' ? 'UI-KIT' : 'BRD'" style="text-transform: uppercase" />
                        </label>
                        <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">Name
                            <input v-model="form.name" required minlength="2" maxlength="120" :placeholder="form.kind === 'design' ? 'Company UI kit' : 'Business Requirements Document'" />
                        </label>
                        <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">For
                            <select v-model="form.scope">
                                <option value="all">All projects</option>
                                <option value="project" :disabled="!project">{{ project ? `${project.name} only` : 'This project only' }}</option>
                            </select>
                        </label>
                    </div>

                    <fieldset style="margin: 0; padding: 10px 14px 12px; border: 1px solid var(--border); border-radius: 10px">
                        <legend style="padding: 0 6px; font-size: 12px; color: var(--muted)">{{ form.kind === 'design' ? 'In a project that uses it, apply it to' : 'Always use it in these steps (optional)' }}</legend>
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 6px 14px">
                            <label v-for="(label, key) in targets" :key="key" style="display: flex; gap: 8px; align-items: center; font-size: 13px; cursor: pointer">
                                <input v-model="form.use_for" type="checkbox" :value="key" style="width: 16px; height: 16px; padding: 0" />{{ label }}
                            </label>
                        </div>
                        <div style="font-size: 12px; color: var(--muted); margin-top: 8px">
                            <template v-if="form.kind === 'design'">A UI design is optional: Ghost lists it when a new project starts, and a request can name it ("restyle with {{ form.code || 'UI-KIT' }}"). The Architect and DevOps also get the chosen design to set up its theme.</template>
                            <template v-else>Tick none to use it only when a request names it, e.g. "write the {{ form.code || 'BRD' }}".</template>
                        </div>
                    </fieldset>

                    <div v-if="form.kind === 'design'" style="display: flex; flex-direction: column; gap: 6px">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 12px; color: var(--muted)">
                            <span>Reference images: screenshots or mockups of how it should look (paste, or upload; up to 12)</span>
                            <button type="button" class="btn" style="min-height: 28px; padding: 0 10px; font-size: 12px" :disabled="form.images.length >= 12" @click="imageInput?.click()">Upload images</button>
                        </div>
                        <ul v-if="form.images.length || uploading" style="list-style: none; margin: 0; padding: 0; display: flex; gap: 8px; flex-wrap: wrap">
                            <li v-for="img in form.images" :key="img" style="position: relative; width: 120px; height: 80px; border-radius: 8px; overflow: hidden; border: 1px solid var(--border); background: var(--panel2)">
                                <a :href="imageUrl(img)" target="_blank" rel="noopener"><img :src="imageUrl(img)" alt="Design reference" style="width: 100%; height: 100%; object-fit: cover" /></a>
                                <button type="button" aria-label="Remove image" title="Remove" style="position: absolute; top: 3px; right: 3px; width: 20px; height: 20px; border-radius: 50%; border: 0; padding: 0; display: grid; place-items: center; background: rgba(0, 0, 0, 0.65); color: #fff; cursor: pointer; font-size: 13px; line-height: 1" @click="form.images = form.images.filter((x) => x !== img)">×</button>
                            </li>
                            <li v-for="n in uploading" :key="`u${n}`" style="width: 120px; height: 80px; border-radius: 8px; border: 1px dashed var(--border); display: grid; place-items: center"><span class="busy-spinner" aria-label="Uploading" /></li>
                        </ul>
                        <div v-else style="font-size: 12px; color: var(--muted); border: 1px dashed var(--border); border-radius: 8px; padding: 14px; text-align: center">Paste a screenshot here (Ctrl+V) or upload one.</div>
                        <input ref="imageInput" type="file" accept="image/png,image/jpeg,image/webp,image/gif" multiple hidden @change="addImages($event.target.files); $event.target.value = ''" />
                    </div>
                    <label style="display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--muted)">
                        <span style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap">
                            <span>{{ form.kind === 'design' ? 'Style guide (optional with images): colours, fonts, spacing, components, do and don\'t' : 'Template (Markdown: headings, the order of sections, guidance for each)' }}</span>
                            <span style="display: flex; gap: 8px; align-items: center">
                                <span v-if="form.source" class="mono" style="font-size: 11px">{{ form.source }}</span>
                                <button type="button" class="btn" style="min-height: 28px; padding: 0 10px; font-size: 12px" :disabled="importing" @click="fileInput?.click()">{{ importing ? 'Reading…' : 'Upload .docx / .md / .txt' }}</button>
                            </span>
                        </span>
                        <textarea v-model="form.body" class="mono" :rows="form.kind === 'design' ? 12 : 18" :required="form.kind !== 'design' || !form.images.length" minlength="20" maxlength="100000" :placeholder="form.kind === 'design' ? '## Colours\nPrimary #0B5FFF, surface #FFFFFF, text #1A1A1A\n## Type\nInter; headings 600; body 14px\n## Components\nButtons: 8px radius, ...' : '# Business Requirements Document\n## 1. Executive summary\n## 2. Business objectives\n## 3. Scope\n...'" style="font-size: 12.5px; line-height: 1.55; resize: vertical" />
                    </label>
                    <input ref="fileInput" type="file" accept=".docx,.md,.markdown,.txt" hidden @change="importFile($event.target.files[0]); $event.target.value = ''" />
                    <p style="margin: 0; font-size: 12px; color: var(--muted)">Word files keep headings, lists and tables; logos, styles and page layout are dropped. For a PDF, copy its text in.</p>
                </div>

                <footer style="display: flex; gap: 8px; align-items: center; justify-content: flex-end; flex-wrap: wrap; padding: 14px 18px; border-top: 1px solid var(--border)">
                    <p v-if="error" role="alert" style="margin: 0 auto 0 0; color: var(--red); font-size: 13px">{{ error }}</p>
                    <button class="btn" type="button" :disabled="busy" @click="form = null">Cancel</button>
                    <button class="btn btn-p" type="submit" :disabled="busy || importing || uploading > 0">Save</button>
                </footer>
            </form>
        </div>
    </section>
</template>
