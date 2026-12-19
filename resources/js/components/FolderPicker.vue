<script setup>
import { computed, nextTick, onMounted, ref } from 'vue';
import { useDashboardStore } from '../stores/dashboard';

// Browses folders on the Ghost side (under GHOST_PROJECTS_ROOT and the playground), since a browser folder dialog
// cannot give a server path. New folder makes an empty one, e.g. for a test project.
const props = defineProps({ start: { type: String, default: '' } });
const emit = defineEmits(['pick', 'close']);

const store = useDashboardStore();
const listing = ref(null);
const busy = ref(false);
const error = ref('');
const filter = ref('');

const dirs = computed(() => {
    const q = filter.value.trim().toLowerCase();
    const all = listing.value?.dirs ?? [];
    return q ? all.filter((d) => d.name.toLowerCase().includes(q)) : all;
});

// Breadcrumb from the projects root down to the current folder.
const crumbs = computed(() => {
    const path = listing.value?.path;
    if (!path) return [];
    const root = listing.value.roots.find((r) => path === r || path.startsWith(`${r}/`)) ?? path;
    const parts = path.slice(root.length).split('/').filter(Boolean);
    return [{ name: root, path: root }, ...parts.map((name, i) => ({ name, path: `${root}/${parts.slice(0, i + 1).join('/')}` }))];
});

async function open(path = '') {
    busy.value = true;
    error.value = '';
    try {
        listing.value = await store.browse(path);
        filter.value = '';
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}

const filterInput = ref(null);

// New folder: an inline name field in the toolbar.
const naming = ref(false);
const newName = ref('');
const nameInput = ref(null);
async function startNaming() {
    naming.value = true;
    newName.value = '';
    error.value = '';
    await nextTick();
    nameInput.value?.focus();
}
async function createFolder() {
    const name = newName.value.trim();
    if (!name || busy.value || !listing.value?.path) return;
    busy.value = true;
    error.value = '';
    try {
        const made = await store.makeFolder(listing.value.path, name);
        naming.value = false;
        busy.value = false;
        await open(made.path);
    } catch (e) {
        error.value = e.message;
        busy.value = false;
    }
}


onMounted(async () => {
    filterInput.value?.focus();
    await open(props.start);
    // A typed path that is not browsable: start from the projects root instead.
    if (!listing.value && props.start) await open('');
});
</script>

<template>
    <div role="dialog" aria-modal="true" aria-label="Choose a project folder" style="position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent)" @click.self="emit('close')" @keydown.esc="emit('close')">
        <div class="card" style="width: 100%; max-width: 640px; max-height: 80vh; display: flex; flex-direction: column; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45)">
            <header style="display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--border)">
                <div style="min-width: 0">
                    <h2 style="margin: 0; font-size: 16px">Choose a project folder</h2>
                    <nav v-if="crumbs.length" aria-label="Current folder" class="mono" style="margin-top: 4px; font-size: 12px; color: var(--muted); display: flex; flex-wrap: wrap; gap: 2px">
                        <template v-for="(c, i) in crumbs" :key="c.path">
                            <span v-if="i">/</span>
                            <button type="button" style="all: unset; cursor: pointer; color: inherit" :style="{ color: i === crumbs.length - 1 ? 'var(--text)' : undefined }" @click="open(c.path)">{{ c.name }}</button>
                        </template>
                    </nav>
                    <p v-else style="margin: 4px 0 0; font-size: 12px; color: var(--muted)">Projects roots</p>
                </div>
                <button type="button" class="btn" style="min-height: 32px" @click="emit('close')">Close</button>
            </header>

            <div style="display: flex; gap: 8px; padding: 10px 18px; border-bottom: 1px solid var(--border)">
                <button v-if="listing?.parent !== null && listing?.parent !== undefined" type="button" class="btn" style="min-height: 34px" :disabled="busy" @click="open(listing.parent)">↑ Up</button>
                <template v-if="naming">
                    <label for="picker-new" class="sr-only">New folder name</label>
                    <input id="picker-new" ref="nameInput" v-model="newName" placeholder="new-folder-name" style="flex: 1 1 auto" @keydown.enter.prevent="createFolder" @keydown.esc.stop="naming = false" />
                    <button type="button" class="btn btn-p" style="min-height: 34px" :disabled="busy || !newName.trim()" @click="createFolder">Create</button>
                    <button type="button" class="btn" style="min-height: 34px" @click="naming = false">Cancel</button>
                </template>
                <template v-else>
                    <label for="picker-filter" class="sr-only">Filter folders</label>
                    <input id="picker-filter" ref="filterInput" v-model="filter" placeholder="Filter…" style="flex: 1 1 auto" />
                    <button v-if="listing?.path" type="button" class="btn" style="min-height: 34px" :disabled="busy" title="Make an empty folder here, e.g. for a test project" @click="startNaming">+ New folder</button>
                </template>
            </div>

            <p v-if="error" style="margin: 0; padding: 10px 18px; color: var(--red); font-size: 13px">{{ error }}</p>

            <ul style="flex: 1 1 auto; min-height: 160px; overflow: auto; margin: 0; padding: 6px 8px; list-style: none" :aria-busy="busy">
                <li v-for="d in dirs" :key="d.path">
                    <button type="button" style="all: unset; box-sizing: border-box; width: 100%; display: flex; align-items: center; gap: 10px; padding: 8px 10px; border-radius: 8px; cursor: pointer" class="picker-row" @click="open(d.path)" @dblclick="emit('pick', d.path)">
                        <span aria-hidden="true">📁</span>
                        <span style="flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ d.name }}</span>
                        <span v-if="d.onboarded" class="chip" style="color: var(--green)">onboarded</span>
                        <span v-else-if="d.git" class="chip">git</span>
                    </button>
                </li>
                <li v-if="!busy && listing && !dirs.length" style="padding: 16px 10px; color: var(--muted); font-size: 13px">
                    {{ filter ? 'No folder matches.' : 'No subfolders.' }}
                </li>
            </ul>

            <footer style="display: flex; gap: 8px; justify-content: space-between; align-items: center; padding: 14px 18px; border-top: 1px solid var(--border)">
                <span class="mono" style="font-size: 12px; color: var(--muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ listing?.path ?? '' }}</span>
                <div style="display: flex; gap: 8px; flex: none">
                    <button type="button" class="btn" @click="emit('close')">Cancel</button>
                    <button type="button" class="btn btn-p" :disabled="busy || !listing?.path" @click="emit('pick', listing.path)">Select this folder</button>
                </div>
            </footer>
        </div>
    </div>
</template>

<style scoped>
.picker-row:hover,
.picker-row:focus-visible {
    background: var(--panel2);
}
.picker-row:focus-visible {
    outline: 2px solid var(--accent);
}
</style>
