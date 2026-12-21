<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import CopyButton from './CopyButton.vue';
import { api } from '../lib/api';
import { handoffCommands, shq } from '../lib/git';
import { useDashboardStore } from '../stores/dashboard';

// "Ready for you": Ghost suggests the git text, you copy it and run git yourself. Nothing here runs git.
const props = defineProps({
    approval: { type: Object, required: true },
    decide: { type: Function, default: null },
    // An earlier run's card (from Runs): copy only, the run is already closed.
    readonly: { type: Boolean, default: false },
});
defineEmits(['close']);

const p = computed(() => props.approval.payload ?? {});
// You said you will not commit through Ghost's suggestions: no git text, only the changes.
const git = computed(() => p.value.suggestions !== null);
const s = reactive({ branch: '', commit: '', pr_title: '', pr_body: '', ...(props.approval.payload?.suggestions ?? {}) });
const commands = computed(() => handoffCommands({ ...s, ...as, paths: p.value.paths ?? null }));

// Who commits: starts with the name and email from Settings; empty = your own git config.
const as = reactive({ name: '', email: '' });
const savedAs = ref(null); // null until Settings is loaded
const asError = ref('');
const asChanged = computed(() => savedAs.value !== null && (as.name.trim() !== savedAs.value.name || as.email.trim() !== savedAs.value.email));
const takeAs = ({ values }) => {
    savedAs.value = { name: values.commit_name ?? '', email: values.commit_email ?? '' };
    Object.assign(as, savedAs.value);
};
onMounted(async () => {
    if (!git.value) return;
    const settings = await api.get('/settings').catch(() => null);
    if (settings && !as.name && !as.email) takeAs(settings);
});
async function keepAs() {
    asError.value = '';
    try {
        takeAs(await api.patch('/settings', { commit_name: as.name.trim() || null, commit_email: as.email.trim() || null }));
    } catch (e) {
        asError.value = e.message;
    }
}
const prCommand = computed(() => `gh pr create --title ${shq(s.pr_title)} --body ${shq(s.pr_body)}`);

const store = useDashboardStore();
const gitOff = ref(false);
// Turn git suggestions off for this project: later runs just finish, with no card.
async function stopSuggestions() {
    try {
        await store.updateProject(store.project.id, { suggest_git: false });
        gitOff.value = true;
    } catch (e) {
        error.value = e.message;
    }
}

const feedback = ref('');
const busy = ref(false);
const error = ref('');

async function submit(approved) {
    if (!approved && !feedback.value.trim()) {
        error.value = 'Tell Ghost what to change.';
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        await props.decide({ approved, feedback: approved ? null : feedback.value.trim() });
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div role="dialog" aria-modal="true" aria-label="Ready for you" style="position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent)" @click.self="$emit('close')">
        <div class="card" style="width: 100%; max-width: 880px; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45)">
            <header style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--border)">
                <div>
                    <div class="lbl" style="color: var(--green)">Ready for you</div>
                    <h2 style="margin: 2px 0 0; font-size: 16px">Your changes are in the working tree</h2>
                    <div style="font-size: 12px; color: var(--muted); margin-top: 4px">
                        Ghost made no commits and switched no branches. Compared with <span class="mono">{{ p.base ?? 'HEAD' }}</span>.
                        <template v-if="git">Edit the suggestions, copy them, run git yourself.</template>
                        <template v-else>You chose to handle git your own way, so there are no git suggestions.</template>
                    </div>
                </div>
                <button type="button" class="btn" aria-label="Close" style="min-height: 32px" @click="$emit('close')">Close</button>
            </header>

            <div style="flex: 1 1 auto; min-height: 0; overflow: auto; padding: 16px 18px; display: flex; flex-direction: column; gap: 16px">
                <section style="display: flex; flex-direction: column; gap: 6px">
                    <div class="lbl">Changes</div>
                    <pre class="mono" style="margin: 0; padding: 10px 12px; border-radius: 8px; background: var(--code); font-size: 12px; white-space: pre-wrap; max-height: 180px; overflow: auto">{{ p.diff_stat || '(no changes)' }}</pre>
                    <div v-if="p.verdicts?.length" style="display: flex; gap: 6px; flex-wrap: wrap">
                        <span v-for="v in p.verdicts" :key="v.step" class="chip" :style="{ color: v.ok ? 'var(--green)' : 'var(--red)', fontWeight: 600 }">
                            <span class="dot" :style="{ background: v.ok ? 'var(--green)' : 'var(--red)' }" />{{ v.step }}: {{ v.result ?? (v.ok ? 'pass' : 'changes') }}
                        </span>
                    </div>
                </section>

                <section v-if="p.findings?.length" style="display: flex; flex-direction: column; gap: 6px">
                    <div class="lbl" style="color: var(--amber)">Findings not fixed (the fix step was not in this request)</div>
                    <details v-for="(f, i) in p.findings" :key="i" open style="border: 1px solid color-mix(in srgb, var(--amber) 45%, var(--border)); border-radius: 8px; padding: 8px 10px">
                        <summary style="cursor: pointer; font-size: 13px; font-weight: 600">{{ f.agent }} · {{ f.step }}<span v-if="f.story"> · story {{ f.story }}</span></summary>
                        <pre class="mono" style="margin: 8px 0 0; font-size: 12px; white-space: pre-wrap">{{ f.text }}</pre>
                    </details>
                </section>

                <section v-if="git" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 12px">
                    <div style="display: flex; flex-direction: column; gap: 6px">
                        <label for="h-branch" class="lbl">Branch</label>
                        <div style="display: flex; gap: 6px"><input id="h-branch" v-model="s.branch" class="mono" style="flex: 1 1 auto; min-width: 0" /><CopyButton :text="s.branch" /></div>
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 6px">
                        <label for="h-title" class="lbl">PR title</label>
                        <div style="display: flex; gap: 6px"><input id="h-title" v-model="s.pr_title" style="flex: 1 1 auto; min-width: 0" /><CopyButton :text="s.pr_title" /></div>
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 6px">
                        <div style="display: flex; justify-content: space-between; align-items: center"><label for="h-commit" class="lbl">Commit message</label><CopyButton :text="s.commit" /></div>
                        <textarea id="h-commit" v-model="s.commit" rows="4" class="mono" style="resize: vertical; font-size: 12px" />
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 6px">
                        <div style="display: flex; justify-content: space-between; align-items: center"><label for="h-body" class="lbl">PR body</label><CopyButton :text="s.pr_body" /></div>
                        <textarea id="h-body" v-model="s.pr_body" rows="4" style="resize: vertical; font-size: 13px" />
                    </div>
                    <div style="grid-column: 1 / -1; display: flex; flex-direction: column; gap: 6px">
                        <div class="lbl">Commit as</div>
                        <div style="display: flex; gap: 6px; flex-wrap: wrap">
                            <input v-model="as.name" aria-label="Name of who commits" maxlength="100" placeholder="Name (empty: from your git config)" style="flex: 1 1 220px; min-width: 0" />
                            <input v-model="as.email" aria-label="Email of who commits" type="email" maxlength="190" placeholder="Email (empty: from your git config)" style="flex: 1 1 220px; min-width: 0" />
                            <button v-if="asChanged" type="button" class="btn" title="Use this name and email in every project from now on" @click="keepAs">Save as default</button>
                        </div>
                        <p v-if="asError" role="alert" style="margin: 0; font-size: 12px; color: var(--red)">{{ asError }}</p>
                    </div>
                </section>

                <section v-if="git" style="display: flex; flex-direction: column; gap: 6px">
                    <div style="display: flex; justify-content: space-between; align-items: center">
                        <div class="lbl">Commands to run yourself</div>
                        <CopyButton :text="commands" label="Copy commands" />
                    </div>
                    <pre class="mono" style="margin: 0; padding: 10px 12px; border-radius: 8px; background: var(--code); font-size: 12px; white-space: pre-wrap; overflow-wrap: anywhere">{{ commands }}</pre>
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px">
                        <span class="mono" style="font-size: 11px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ prCommand }}</span>
                        <CopyButton :text="prCommand" label="Copy gh command" />
                    </div>
                    <p v-if="Array.isArray(p.paths)" style="margin: 0; font-size: 12px; color: var(--muted)">Stages only the {{ p.paths.filter((f) => !f.startsWith('.aiw/')).length }} file(s) this run changed; your other uncommitted work stays out.</p>
                    <p v-else style="margin: 0; font-size: 12px; color: var(--muted)">Review <span class="mono">git status</span> first: <span class="mono">git add -A</span> stages everything in the folder.</p>
                </section>
            </div>

            <footer v-if="!readonly && decide" style="display: flex; flex-direction: column; gap: 10px; padding: 14px 18px; border-top: 1px solid var(--border)">
                <label for="h-feedback" class="sr-only">Ask for changes</label>
                <textarea id="h-feedback" v-model="feedback" rows="2" placeholder="Not right yet? Tell the developer what to change…" />
                <p v-if="error" style="margin: 0; color: var(--red); font-size: 13px">{{ error }}</p>
                <div style="display: flex; gap: 8px; justify-content: flex-end; align-items: center; flex-wrap: wrap">
                    <span v-if="gitOff" role="status" style="margin-right: auto; font-size: 12px; color: var(--muted)">Off for this project. Turn it back on with the Git pill in the request bar.</span>
                    <button v-else-if="store.project?.suggest_git !== false" class="btn" type="button" style="margin-right: auto" title="Later runs in this project just finish, with no card" @click="stopSuggestions">Stop git suggestions for this project</button>
                    <button class="btn" type="button" :disabled="busy || !feedback.trim()" @click="submit(false)">Request changes</button>
                    <button class="btn btn-p" type="button" :disabled="busy" @click="submit(true)">Done</button>
                </div>
            </footer>
        </div>
    </div>
</template>
