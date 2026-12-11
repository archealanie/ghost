<script setup>
import { storeToRefs } from 'pinia';
import { useDashboardStore } from '../stores/dashboard';

const store = useDashboardStore();
const { project, projects, engines, approvals, connected, isBusy } = storeToRefs(store);
</script>

<template>
    <aside class="flex w-60 shrink-0 flex-col border-r border-slate-800 bg-slate-950 p-4">
        <div class="mb-5 flex items-center gap-3">
            <div class="grid size-9 place-items-center rounded-lg bg-indigo-500/20 text-lg text-indigo-300">👻</div>
            <div>
                <div class="font-semibold text-white">Ghost</div>
                <div class="text-xs text-slate-500">your AI workforce</div>
            </div>
        </div>

        <div class="mb-5 rounded-lg border border-slate-800 bg-slate-900/60 p-3">
            <div class="text-[10px] font-semibold tracking-wider text-slate-500 uppercase">Current project</div>
            <select
                v-if="projects.length > 1"
                class="mt-1 w-full rounded bg-transparent font-medium text-white focus:outline-none"
                :value="store.projectId"
                @change="store.selectProject(Number($event.target.value))"
            >
                <option v-for="p in projects" :key="p.id" :value="p.id" class="bg-slate-900">{{ p.name }}</option>
            </select>
            <div v-else class="mt-1 font-medium text-white">{{ project?.name ?? 'No project yet' }}</div>
            <div v-if="project" class="truncate font-mono text-[11px] text-slate-500" :title="project.path">{{ project.path }}</div>
        </div>

        <nav class="space-y-1 text-sm">
            <RouterLink
                to="/"
                class="flex items-center justify-between rounded-md px-3 py-2 hover:bg-slate-900"
                active-class="bg-slate-900 font-semibold text-white"
            >
                <span>Organization</span>
                <span v-if="approvals.length" class="rounded-full bg-amber-400 px-1.5 text-xs font-semibold text-slate-950">{{ approvals.length }}</span>
                <span v-else-if="isBusy" class="flex items-center gap-1 text-xs text-sky-400"><span class="size-1.5 rounded-full bg-sky-400" />live</span>
            </RouterLink>
            <RouterLink to="/projects" class="block rounded-md px-3 py-2 hover:bg-slate-900" active-class="bg-slate-900 font-semibold text-white">
                Projects
            </RouterLink>
            <a href="/horizon" target="_blank" class="block rounded-md px-3 py-2 text-slate-400 hover:bg-slate-900">Queues</a>
        </nav>

        <div class="mt-auto space-y-2 text-sm">
            <div class="text-[10px] font-semibold tracking-wider text-slate-500 uppercase">Engines</div>
            <div v-for="(label, key) in engines" :key="key" class="flex items-center justify-between">
                <span class="flex items-center gap-2"><span class="size-2 rounded-full bg-slate-500" />{{ label }}</span>
                <span class="text-xs text-slate-500">CLI login</span>
            </div>
            <div class="flex items-center gap-2 border-t border-slate-800 pt-3 text-xs text-slate-500">
                <span class="size-1.5 rounded-full" :class="connected ? 'bg-emerald-400' : 'bg-slate-600'" />
                {{ connected ? 'realtime connected' : 'realtime offline' }}
            </div>
        </div>
    </aside>
</template>
