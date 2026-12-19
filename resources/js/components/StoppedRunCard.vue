<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useDashboardStore } from '../stores/dashboard';
import CopyButton from './CopyButton.vue';

// After Stop: what this run changed (files that were already dirty or untracked before it started are yours
// and are left out), plus commands scoped to those files that you can copy. Ghost runs none of them.
const props = defineProps({ request: { type: Object, required: true } });
const store = useDashboardStore();
const git = ref(null);
const error = ref('');
const showAll = ref(false);

async function load() {
    error.value = '';
    try {
        git.value = await store.requestGit(props.request.id);
    } catch (e) {
        error.value = e.message;
    }
}
onMounted(load);
watch(() => props.request.id, load);

const KIND = {
    new: ['new', 'var(--green)'],
    added: ['added', 'var(--green)'],
    modified: ['edited', 'var(--info)'],
    deleted: ['deleted', 'var(--red)'],
    removed: ['gone', 'var(--red)'],
    reverted: ['back to clean', 'var(--amber)'],
};
const own = computed(() => (git.value?.changes ?? []).filter((c) => !c.mixed && !c.path.startsWith('.aiw/')));
const mixed = computed(() => (git.value?.changes ?? []).filter((c) => c.mixed));
const listed = computed(() => (showAll.value ? own.value : own.value.slice(0, 8)));

/** HEAD against where the run started: verified, not assumed. */
const headLine = computed(() => {
    const g = git.value;
    if (!g?.start_head) return null;
    const branchMoved = g.start_branch && g.branch && g.start_branch !== g.branch;
    if (branchMoved) return { text: `You are on ${g.branch} now; the run started on ${g.start_branch}.`, warn: true };
    if (g.commits_since === 0) return { text: `No new commits on ${g.branch ?? 'HEAD'} since the run started.`, warn: false };
    if (g.commits_since > 0) return { text: `${g.commits_since} commit(s) on ${g.branch ?? 'HEAD'} since the run started. Ghost doesn't commit: check them with git log.`, warn: true };
    return { text: `HEAD moved since the run started (started at ${g.start_head.slice(0, 7)}).`, warn: true };
});
</script>

<template>
    <section class="card" aria-label="Stopped run" style="padding: 12px 14px; display: flex; flex-direction: column; gap: 10px; border-color: color-mix(in srgb, var(--red) 50%, var(--border))">
        <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px">
            <span style="font-weight: 600; color: var(--red)">Stopped</span>
            <button class="btn" type="button" style="min-height: 28px; padding: 0 10px; font-size: 12px" @click="load">Refresh</button>
        </div>
        <p v-if="error" style="margin: 0; font-size: 12px; color: var(--red)">{{ error }}</p>
        <p v-else-if="git && !git.repo" style="margin: 0; font-size: 12px; color: var(--muted)">This folder is not a git repository, so Ghost can't list what the run changed.</p>

        <template v-else-if="git">
            <p v-if="headLine" style="margin: 0; font-size: 12px" :style="{ color: headLine.warn ? 'var(--amber)' : 'var(--muted)' }">{{ headLine.text }}</p>

            <!-- Older runs: no snapshot from the start, so nothing can be told apart. No undo commands then. -->
            <template v-if="git.changes === null">
                <p style="margin: 0; font-size: 12px; color: var(--amber)">This run started before Ghost kept a snapshot of your folder, so it can't tell the run's changes from your own. Check <span class="mono">git status</span> by hand.</p>
            </template>

            <template v-else>
                <div class="lbl">Changed by this run · {{ own.length }} file{{ own.length === 1 ? '' : 's' }}</div>
                <p v-if="!own.length" style="margin: 0; font-size: 12px; color: var(--muted)">Nothing. Files that were already changed or untracked before the run are yours and not listed.</p>
                <ul v-else style="margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 3px">
                    <li v-for="c in listed" :key="c.path" style="display: flex; align-items: center; gap: 8px; font-size: 12px; min-width: 0">
                        <span style="font-size: 10px; font-weight: 700; text-transform: uppercase; flex: none; width: 52px" :style="{ color: KIND[c.kind]?.[1] }">{{ KIND[c.kind]?.[0] ?? c.kind }}</span>
                        <span class="mono" style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap" :title="c.path">{{ c.path }}</span>
                    </li>
                </ul>
                <button v-if="own.length > 8" type="button" class="btn" style="min-height: 26px; font-size: 12px" @click="showAll = !showAll">{{ showAll ? 'Show fewer' : `Show all ${own.length}` }}</button>

                <div v-if="mixed.length" style="display: flex; flex-direction: column; gap: 4px; padding: 8px 10px; border-radius: 8px; background: color-mix(in srgb, var(--amber) 10%, var(--panel))">
                    <div style="font-size: 12px; font-weight: 600; color: var(--amber)">Check by hand · {{ mixed.length }}</div>
                    <div style="font-size: 12px; color: var(--muted)">You had uncommitted edits in these before the run, and they changed. Undo commands leave them alone; compare with <span class="mono">git diff -- &lt;file&gt;</span>.</div>
                    <div v-for="c in mixed" :key="c.path" class="mono" style="font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap" :title="c.path">{{ c.path }} <span style="color: var(--muted)">· {{ KIND[c.kind]?.[0] ?? c.kind }}</span></div>
                </div>

                <template v-if="git.undo.length">
                    <div style="font-size: 12px; color: var(--muted)">Want the run's changes gone? Copy and run these yourself. They only touch the files listed above:</div>
                    <div v-for="u in git.undo" :key="u.command" style="display: flex; flex-direction: column; gap: 4px">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px">
                            <span style="font-size: 12px">{{ u.label }}</span>
                            <CopyButton :text="u.command" />
                        </div>
                        <code class="mono" style="font-size: 11px; padding: 6px 8px; border-radius: 6px; background: var(--code); max-height: 72px; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere">{{ u.command }}</code>
                    </div>
                </template>
                <p style="margin: 0; font-size: 11px; color: var(--muted)">Ghost's own notes in <span class="mono">.aiw/</span> are not listed and stay.</p>
            </template>
        </template>
    </section>
</template>
