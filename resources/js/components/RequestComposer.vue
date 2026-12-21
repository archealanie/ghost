<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { api } from '../lib/api';
import { storeToRefs } from 'pinia';
import { useRouter } from 'vue-router';
import { useDashboardStore } from '../stores/dashboard';
import { STOP_PATTERN } from '../lib/git';
import PillSelect from './PillSelect.vue';
import { AGENT_NAMES, STEP_LABELS } from '../lib/agents';

// questionsOnly: show only Ghost's open questions here (the page shows its other notes in the live stream).
const props = defineProps({ id: { type: String, default: 'ask' }, questionsOnly: { type: Boolean, default: false } });

const store = useDashboardStore();
const { projects, projectId, project, isBusy, currentRequest, phasePresets, waiting } = storeToRefs(store);
const router = useRouter();

const ask = ref('');
const type = ref('auto');
const busy = ref(false);
const error = ref('');
const note = ref('');
const confirmStop = ref(false);
const preset = ref('full');

// Git suggestions at the end of each run: a project setting, saved as soon as you change it.
const GIT_OPTIONS = [
    { value: 'on', label: 'Git suggestions', hint: 'End with branch, commit and PR text to copy' },
    { value: 'off', label: 'No git', hint: 'Just finish: no suggestions, no "Ready for you" card' },
];
const git = computed(() => (project.value?.suggest_git === false ? 'off' : 'on'));
async function changeGit(v) {
    if (!project.value) return;
    try {
        await store.updateProject(project.value.id, { suggest_git: v === 'on' });
    } catch (e) {
        error.value = e.message;
    }
}

// The project's last choice, remembered on the backend.
watch(
    () => project.value?.default_phases?.preset,
    (p) => (preset.value = p && p !== 'custom' ? p : 'full'),
    { immediate: true },
);

const presets = computed(() => (phasePresets.value.length ? phasePresets.value : [{ key: 'full', label: 'Full cycle' }]));

async function changeProject(id) {
    await store.selectProject(Number(id));
}
function onboard() {
    router.push('/projects?onboard=1');
}

// Options for the pill dropdowns, each with a one-line hint.
const projectOptions = computed(() => projects.value.map((p) => ({ value: p.id, label: p.name, hint: p.path })));
const TYPES = [
    { value: 'auto', label: 'Ghost decides', hint: 'Ghost reads the request and picks the type' },
    { value: 'feature', label: 'Feature', hint: 'Add something new, story by story' },
    { value: 'adjustment', label: 'Adjustment', hint: 'A small change to existing behaviour' },
    { value: 'bugfix', label: 'Bugfix', hint: 'Reproduce, fix and verify a bug' },
    { value: 'question', label: 'Question', hint: 'Just an answer: one agent, no code changes' },
    { value: 'setup', label: 'Local environment', hint: 'DevOps starts the project with Docker, installs, migrates and reports' },
    { value: 'new_project', label: 'New project', hint: 'Start a new app from a brief' },
];
const PRESET_HINTS = {
    full: 'Every step, from plan to docs',
    quick: 'Build, then one combined check (tests, build, the diff); one fix round',
    plan: 'Spec and plan only; no code is written',
    implement: 'Write the code; skip review and tests',
    implement_review: 'Write the code, then a code review',
    review: 'Review your uncommitted changes',
    test: 'Run and check the tests',
};
const stepsText = (steps) => (steps ?? []).map((s) => STEP_LABELS[s] ?? s).join(' → ');
const presetOptions = computed(() =>
    presets.value.map((p) => ({ value: p.key, label: p.label, hint: p.saved ? `Saved · ${stepsText(p.steps)}${p.developers?.length === 1 ? ` · ${AGENT_NAMES[p.developers[0]]} only` : ''}` : (PRESET_HINTS[p.key] ?? stepsText(p.steps)) })),
);
// An option you deleted is no longer offered: fall back to the full cycle.
watch(presets, (list) => {
    if (!list.some((p) => p.key === preset.value)) preset.value = 'full';
});

async function guarded(fn) {
    busy.value = true;
    error.value = '';
    note.value = '';
    try {
        await fn();
    } catch (e) {
        // The backend's safety net: a stop-like message while a run is active.
        if (e.data?.hint === 'stop') confirmStop.value = true;
        else {
            error.value = e.message;
            store.say('ghost', `That didn't work: ${e.message}`);
        }
    } finally {
        busy.value = false;
    }
}

const TYPE_NAMES = { new_project: 'New project', feature: 'Feature', adjustment: 'Adjustment', bugfix: 'Bugfix', question: 'Question', setup: 'Local environment', onboarding: 'Onboarding' };

/** Start a new request with this text (Ghost said it is new, or you chose that). */
async function startNew(text) {
    const created = await store.submitRequest({ body: text, type: type.value, phasePreset: preset.value, attachments: attachmentPaths(), intent: 'new' });
    clearImages();
    store.say('ghost', created.status === 'waiting'
        ? `Queued #${created.id} “${created.title}”. It starts when the current run finishes.`
        : `Started #${created.id} “${created.title}” as ${TYPE_NAMES[created.type] ?? created.type}.`);
}

/** Enter / main button: Ghost reads the message and answers. It continues, asks, passes a note on, or starts something new. */
async function primary() {
    const text = ask.value.trim();
    if (!text || busy.value) return;
    if (!projectId.value) {
        error.value = 'Onboard a project folder first.';
        return;
    }
    if (isBusy.value && STOP_PATTERN.test(text)) {
        confirmStop.value = true;
        return;
    }
    if (uploading.value) {
        error.value = 'Wait for the attachments to finish uploading.';
        return;
    }
    store.say('you', text);
    ask.value = '';
    await guarded(async () => {
        const a = await store.chat(text);
        if (a.kind === 'new') {
            await startNew(text);
            return;
        }
        if (a.kind === 'message' && images.value.length) {
            store.say('ghost', 'Attachments go with a new request, so I kept them here. Use “Queue as new request” to send them.');
        }
        if (a.kind === 'confirm_stop') confirmStop.value = true;
        store.say('ghost', a.reply, a.choices ? { choices: a.choices, asked: text } : {});
        if (a.kind === 'continued') await store.load();
    });
}

/** You answered Ghost's question by clicking a run. */
async function pickRun(m, choice) {
    store.say('you', `Continue #${choice.id}`);
    store.settle(m.id);
    await guarded(async () => {
        const r = await store.continueRequest(choice.id);
        store.say('ghost', `Continuing #${r.id} “${r.title}” from ${STEP_LABELS[choice.step] ?? choice.step}${choice.story ? `, story ${choice.story}` : ''}. Nothing is planned again.`);
    });
}

/** "Start something new with my message", or Other with what you meant: a new request. */
async function answerNew(m, text, own = false) {
    if (own) store.say('you', text);
    else store.say('you', 'Start something new with my message');
    store.settle(m.id);
    await guarded(() => startNew(text));
}
const otherFor = ref(null); // message id whose Other box is open
const otherText = ref('');

// Keep the newest line in view.
const threadEl = ref(null);
// The input is docked at the bottom of the window, so the chat stays small: the last message, or all on request.
const allChat = ref(false);
const chatShown = computed(() => {
    if (props.questionsOnly) return store.thread.filter((m) => m.choices).slice(-1);
    return allChat.value ? store.thread : store.thread.slice(-1);
});
watch(
    () => [store.thread.length, allChat.value],
    async () => {
        await nextTick();
        if (threadEl.value) threadEl.value.scrollTop = threadEl.value.scrollHeight;
    },
    { immediate: true },
);

// Attachments: images (paste, drop) and documents (Markdown, text, JSON, PDF, Word), via the paperclip too.
// Uploaded to the project's .aiw/attachments/ right away; the request carries their paths so every agent can open them.
const MAX_IMAGES = 10;
const ALLOWED = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'md', 'markdown', 'txt', 'json', 'pdf', 'docx'];
const ACCEPT = ALLOWED.map((e) => `.${e}`).join(',');
const extOf = (name) => (name.match(/\.([a-z0-9]+)$/i)?.[1] ?? '').toLowerCase();
const images = ref([]); // { key, name, ext, isImage, preview, path, uploading }
const fileInput = ref(null);
const dragging = ref(false);
const uploading = computed(() => images.value.some((i) => i.uploading));
const attachmentPaths = () => images.value.filter((i) => i.path).map((i) => i.path);

async function addFiles(fileList) {
    error.value = '';
    for (const file of [...fileList]) {
        const isImage = file.type.startsWith('image/');
        const ext = extOf(file.name || '') || (isImage ? 'png' : '');
        if (!ALLOWED.includes(ext)) {
            error.value = `${file.name || 'That file'}: attach an image, or a Markdown, text, JSON, PDF or Word (.docx) file.`;
            continue;
        }
        if (images.value.length >= MAX_IMAGES) {
            error.value = `Up to ${MAX_IMAGES} attachments per request.`;
            break;
        }
        if (!projectId.value) {
            error.value = 'Onboard a project folder first.';
            break;
        }
        const item = reactive({ key: `${Date.now()}-${Math.random()}`, name: file.name || 'pasted image', ext, isImage, preview: isImage ? URL.createObjectURL(file) : null, path: null, uploading: true });
        images.value.push(item);
        try {
            const form = new FormData();
            form.append('file', file, file.name || `pasted.${ext}`);
            item.path = (await api.upload(`/projects/${projectId.value}/attachments`, form)).path;
        } catch (e) {
            error.value = e.message;
            removeImage(item);
        } finally {
            item.uploading = false;
        }
    }
}
function removeImage(item) {
    if (item.preview) URL.revokeObjectURL(item.preview);
    images.value = images.value.filter((i) => i !== item);
}
function clearImages() {
    images.value.forEach((i) => i.preview && URL.revokeObjectURL(i.preview));
    images.value = [];
}
function onPaste(e) {
    const files = [...(e.clipboardData?.files ?? [])];
    if (!files.length) return;
    if (!e.clipboardData.getData('text')) e.preventDefault(); // a pure file: don't paste its file name as text
    addFiles(files);
}
function onDrop(e) {
    dragging.value = false;
    if (e.dataTransfer?.files?.length) addFiles(e.dataTransfer.files);
}
onBeforeUnmount(clearImages);

/** Explicit: start another request after the current one. */
async function queueNew() {
    const text = ask.value.trim();
    if (!text || busy.value) return;
    if (STOP_PATTERN.test(text)) {
        confirmStop.value = true;
        return;
    }
    await guarded(async () => {
        if (uploading.value) {
            error.value = 'Wait for the attachments to finish uploading.';
            return;
        }
        await store.submitRequest({ body: text, type: type.value, phasePreset: preset.value, queue: true, attachments: attachmentPaths() });
        ask.value = '';
        clearImages();
        note.value = 'Queued. It starts when the current request completes.';
    });
}

const focused = ref(false);

// The bar grows with what you type, up to a limit, then scrolls.
const box = ref(null);
function grow() {
    const el = box.value;
    if (!el) return;
    const MAX_HEIGHT = Math.min(280, Math.round(window.innerHeight * 0.3)); // docked: leave room for the page
    el.style.height = 'auto';
    el.style.height = `${Math.min(el.scrollHeight, MAX_HEIGHT)}px`;
    el.style.overflowY = el.scrollHeight > MAX_HEIGHT ? 'auto' : 'hidden';
}
watch(ask, () => nextTick(grow));

// The bar keeps the accent while a run is going; the line above it shows the running state.
const ring = computed(() => 'var(--accent)');

async function stopNow() {
    confirmStop.value = false;
    if (!currentRequest.value) return;
    await guarded(async () => {
        await store.stopRequest(currentRequest.value.id);
        ask.value = '';
        note.value = 'Stopped. Files stay as they are on disk.';
    });
}
</script>

<template>
    <section aria-label="Send a request" class="card" style="padding: 10px 14px; display: flex; flex-direction: column; gap: 8px">
        <!-- The conversation with Ghost for this project -->
        <div v-if="chatShown.length" class="chat-wrap">
            <div ref="threadEl" class="chat" aria-live="polite">
                <div v-for="m in chatShown" :key="m.id" class="msg" :class="m.from">
                    <span v-if="m.from === 'ghost'" class="avatar" aria-hidden="true">G</span>
                    <div class="bubble">
                        <div class="text">{{ m.text }}</div>
                        <div v-if="m.choices" class="choices">
                            <button v-for="c in m.choices" :key="c.id" type="button" class="choice" :disabled="busy" @click="pickRun(m, c)">
                                <span class="c-title">Continue #{{ c.id }} · {{ c.title }}</span>
                                <span class="c-sub">{{ c.status === 'failed' ? 'Failed' : c.status === 'paused' ? 'Paused' : 'Stopped' }} at {{ STEP_LABELS[c.step] ?? c.step }}<template v-if="c.story"> · story {{ c.story }}</template></span>
                            </button>
                            <button type="button" class="choice" :disabled="busy" @click="answerNew(m, m.asked ?? '')">
                                <span class="c-title">Start something new with my message</span>
                                <span class="c-sub">“{{ m.asked }}”</span>
                            </button>
                            <button v-if="otherFor !== m.id" type="button" class="choice" :disabled="busy" @click="(otherFor = m.id), (otherText = '')">
                                <span class="c-title">Other…</span>
                                <span class="c-sub">Tell me what you mean</span>
                            </button>
                            <form v-else class="other" @submit.prevent="otherText.trim().length >= 5 && (answerNew(m, otherText.trim(), true), (otherFor = null))">
                                <input v-model="otherText" aria-label="What do you mean?" placeholder="What should Ghost do?" />
                                <button class="btn btn-p" type="submit" style="min-height: 32px" :disabled="busy || otherText.trim().length < 5">Send</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            <div v-if="!questionsOnly" class="chat-head">
                <button v-if="store.thread.length > 1" type="button" class="chat-clear" :aria-expanded="allChat" @click="allChat = !allChat">{{ allChat ? 'Show last only' : `Show all ${store.thread.length}` }}</button>
                <button type="button" class="chat-clear" @click="store.clearThread()">Clear</button>
            </div>
        </div>

        <!-- Settings as small pills above the bar. -->
        <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap">
            <PillSelect label="Project" :model-value="projectId" :options="projectOptions" :actions="[{ value: 'add', label: 'Onboard a folder…' }]" placeholder="No project yet" @update:model-value="changeProject" @action="onboard" />
            <PillSelect v-model="type" label="Type" :options="TYPES" />
            <PillSelect v-model="preset" :label="isBusy ? 'If queued, run' : 'Run'" :options="presetOptions" accent />
            <PillSelect v-if="project" label="Git" :model-value="git" :options="GIT_OPTIONS" @update:model-value="changeGit" />
            <button
                type="button"
                class="attach-pill"
                title="Attach images or files: PNG, JPG, WebP, GIF, Markdown, text, JSON, PDF, Word (or paste / drop them in the box)"
                :disabled="images.length >= MAX_IMAGES"
                @click="fileInput?.click()"
            >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.44 11.05l-9.19 9.19a6 6 0 01-8.49-8.49l9.19-9.19a4 4 0 015.66 5.66l-9.2 9.19a2 2 0 01-2.83-2.83l8.49-8.48" /></svg>
                <span>{{ images.length ? `Attached ${images.length}/${MAX_IMAGES}` : 'Attach' }}</span>
            </button>
            <span style="flex-grow: 1" />
            <template v-if="isBusy">
                <button class="btn" type="button" style="min-height: 30px; padding: 0 12px; font-size: 12px; color: var(--red); border-color: color-mix(in srgb, var(--red) 50%, var(--border))" :disabled="busy" @click="confirmStop = true">Stop</button>
                <button class="btn" type="button" style="min-height: 30px; padding: 0 12px; font-size: 12px" :disabled="busy || !ask.trim()" title="Start this as a separate request after the current one completes" @click="queueNew">Queue as new request</button>
            </template>
            <span style="font-size: 11.5px; color: var(--muted)">Ctrl + Enter to send</span>
            <RouterLink to="/tuning" style="font-size: 12px">Tuning…</RouterLink>
        </div>

        <!-- Attachments: image thumbnails, and file tiles with type and name. -->
        <ul v-if="images.length" aria-label="Attachments" style="list-style: none; margin: 0; padding: 0 8px; display: flex; gap: 8px; flex-wrap: wrap">
            <li v-for="img in images" :key="img.key" :title="img.name" :style="{ position: 'relative', width: img.isImage ? '64px' : '170px', height: '64px', borderRadius: '10px', overflow: 'hidden', border: '1px solid var(--border)', background: 'var(--panel2)' }">
                <img v-if="img.isImage" :src="img.preview" :alt="img.name" :style="{ width: '100%', height: '100%', objectFit: 'cover', opacity: img.uploading ? 0.45 : 1 }" />
                <div v-else :style="{ display: 'flex', alignItems: 'center', gap: '8px', height: '100%', padding: '0 26px 0 10px', opacity: img.uploading ? 0.45 : 1 }">
                    <span class="mono" :style="{ flex: 'none', width: '38px', height: '38px', borderRadius: '8px', display: 'grid', placeItems: 'center', fontSize: '10px', fontWeight: 700, textTransform: 'uppercase', color: 'var(--accentText)', background: { pdf: 'var(--red)', docx: 'var(--info)', json: 'var(--amber)' }[img.ext] ?? 'var(--accent)' }">{{ img.ext === 'markdown' ? 'md' : img.ext }}</span>
                    <span style="font-size: 12px; line-height: 1.3; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow-wrap: anywhere">{{ img.name }}</span>
                </div>
                <span v-if="img.uploading" class="busy-spinner" aria-label="Uploading" style="position: absolute; inset: 0; margin: auto; border-color: color-mix(in srgb, var(--accent) 30%, transparent); border-top-color: var(--accent); border-right-color: var(--accent)" />
                <button type="button" :aria-label="`Remove ${img.name}`" title="Remove" style="position: absolute; top: 3px; right: 3px; width: 20px; height: 20px; border-radius: 50%; border: 0; padding: 0; display: grid; place-items: center; background: rgba(0, 0, 0, 0.65); color: #fff; cursor: pointer; font-size: 13px; line-height: 1" @click="removeImage(img)">×</button>
            </li>
        </ul>

        <!-- The request itself: one big rounded bar with the send button inside. Paste or drop images and files on it. -->
        <div
            @paste="onPaste"
            @dragover.prevent="dragging = true"
            @dragleave="dragging = false"
            @drop.prevent="onDrop"
            :style="{
                display: 'flex',
                alignItems: 'flex-end',
                gap: '12px',
                padding: '10px 12px 10px 20px',
                borderRadius: '22px',
                background: 'var(--panel2)',
                border: `1.5px ${dragging ? 'dashed' : 'solid'} ${ring}`,
                boxShadow: focused || dragging ? `0 0 0 4px color-mix(in srgb, ${ring} 28%, transparent)` : `0 0 18px color-mix(in srgb, ${ring} 28%, transparent)`,
                transition: 'border-color .15s, box-shadow .15s',
            }"
        >
            <input ref="fileInput" type="file" :accept="ACCEPT" multiple hidden @change="addFiles($event.target.files); $event.target.value = ''" />
            <label :for="props.id" class="sr-only">{{ isBusy ? 'Message the running agent' : 'Your request' }}</label>
            <textarea
                :id="props.id"
                ref="box"
                v-model="ask"
                rows="1"
                :placeholder="isBusy ? 'Talk to Ghost: notes reach the agent at work, “continue” resumes a paused run…' : 'Ask Ghost to build, fix or change something… (paste images or drop files for reference)'"
                style="flex: 1 1 auto; min-width: 0; min-height: clamp(48px, calc(100vh - 878px), 72px); resize: none; overflow-y: hidden; border: 0; background: transparent; color: var(--text); font-size: 15px; font-weight: 400; line-height: 1.5; padding: 4px 0; outline: none"
                @focus="focused = true"
                @blur="focused = false"
                @keydown.meta.enter="primary"
                @keydown.ctrl.enter="primary"
            />
            <button
                type="button"
                :aria-label="isBusy ? 'Message agent' : 'Send to Ghost'"
                :title="isBusy ? 'Message agent' : 'Send to Ghost'"
                :disabled="busy || !ask.trim()"
                :style="{ flex: 'none', width: '44px', height: '44px', borderRadius: '50%', border: 0, background: ring, color: 'var(--accentText)', cursor: busy || !ask.trim() ? 'not-allowed' : 'pointer', opacity: busy || !ask.trim() ? 0.45 : 1, display: 'grid', placeItems: 'center' }"
                @click="primary"
            >
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7" /></svg>
            </button>
        </div>

        <div v-if="confirmStop" role="alertdialog" aria-label="Stop the current run?" style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap; padding: 10px 12px; border-radius: 10px; background: color-mix(in srgb, var(--red) 12%, var(--panel)); border: 1px solid var(--red)">
            <span style="font-size: 13px; font-weight: 600; flex-grow: 1">Stop the current run? Ghost won't send this as a message or start a new request.</span>
            <button class="btn" type="button" style="min-height: 32px; color: var(--red); border-color: var(--red)" :disabled="busy" @click="stopNow">Stop</button>
            <button class="btn" type="button" style="min-height: 32px" @click="confirmStop = false">Cancel</button>
        </div>

        <!-- Only when there is something to say: the pills above already show where the request goes. -->
        <div v-if="error || note" style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 11.5px; color: var(--muted); padding: 0 8px">
            <span v-if="error" role="alert" style="color: var(--red); font-size: 13px">{{ error }}</span>
            <span v-else role="status" style="font-size: 13px">{{ note }}</span>
        </div>

        <div v-if="waiting.length" style="display: flex; flex-direction: column; gap: 6px; max-height: 20vh; overflow-y: auto; border-top: 1px solid var(--border); padding-top: 10px">
            <div class="lbl">Queued after this run</div>
            <div v-for="w in waiting" :key="w.id" style="display: flex; gap: 8px; align-items: center; font-size: 13px">
                <span style="flex-grow: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ w.title }}</span>
                <button v-if="!isBusy" class="btn" type="button" style="min-height: 28px; padding: 0 10px" @click="guarded(() => store.startWaiting(w.id))">Start now</button>
                <button class="btn" type="button" style="min-height: 28px; padding: 0 10px" @click="guarded(() => store.dropWaiting(w.id))">Remove</button>
            </div>
        </div>
    </section>
</template>

<style scoped>
.chat-wrap { display: flex; align-items: flex-start; gap: 12px; }
.chat-head { flex: none; display: flex; gap: 12px; padding-top: 10px; }
.chat-clear { font: inherit; font-size: 11px; background: none; border: 0; color: var(--muted); cursor: pointer; }
.chat { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; gap: 8px; max-height: min(280px, 26vh); overflow-y: auto; padding: 2px 2px 4px; }
.msg { display: flex; gap: 8px; align-items: flex-start; }
.msg.you { justify-content: flex-end; }
.avatar { flex: none; width: 24px; height: 24px; border-radius: 50%; display: grid; place-items: center; font-size: 11px; font-weight: 700; background: var(--accent); color: var(--accentText); }
.bubble { max-width: min(560px, 85%); padding: 8px 11px; border-radius: 12px; font-size: 13px; line-height: 1.45; white-space: pre-wrap; overflow-wrap: anywhere; }
.msg.ghost .bubble { background: var(--panel2); border: 1px solid var(--border); border-top-left-radius: 4px; }
.msg.you .bubble { background: color-mix(in srgb, var(--accent) 16%, var(--panel)); border: 1px solid color-mix(in srgb, var(--accent) 35%, var(--border)); border-top-right-radius: 4px; }
.choices { display: flex; flex-direction: column; gap: 6px; margin-top: 8px; white-space: normal; }
.choice { font: inherit; text-align: left; display: flex; flex-direction: column; gap: 1px; padding: 7px 10px; border-radius: 8px; border: 1px solid var(--border); background: var(--panel); color: var(--text); cursor: pointer; }
.choice:hover:not(:disabled), .choice:focus-visible { border-color: var(--accent); }
.choice:disabled { opacity: 0.5; cursor: not-allowed; }
.c-title { font-weight: 600; font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.c-sub { font-size: 12px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.other { display: flex; gap: 6px; }
.other input { flex: 1; font: inherit; font-size: 13px; min-height: 32px; padding: 0 10px; border-radius: 8px; border: 1px solid var(--accent); background: var(--panel); color: var(--text); }

.attach-pill {
    font: inherit;
    font-size: 12.5px;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 34px;
    padding: 0 13px;
    border-radius: 999px;
    border: 1px solid var(--border);
    background: var(--panel2);
    color: var(--muted);
    cursor: pointer;
    transition: border-color 0.15s, color 0.15s;
}
.attach-pill:hover:not(:disabled) {
    border-color: color-mix(in srgb, var(--accent) 55%, var(--border));
    color: var(--text);
}
.attach-pill:focus-visible {
    outline: 2px solid var(--accent);
    outline-offset: 2px;
}
.attach-pill:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}
</style>
