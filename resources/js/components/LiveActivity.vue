<script setup>
import { computed } from 'vue';
import { ENGINE_LABELS, STEP_LABELS, time } from '../lib/format';

const props = defineProps({
    activity: { type: Array, required: true },
    request: { type: Object, default: null },
});

const items = computed(() => {
    const rows = props.activity.map((run) => ({
        id: `run-${run.id}`,
        from: 'Ghost',
        to: run.agent_name ?? 'Agent',
        text: `${STEP_LABELS[run.step] ?? run.step} · ${{ running: 'working', succeeded: 'done', failed: 'failed' }[run.status] ?? run.status}`,
        engine: ENGINE_LABELS[run.engine] ?? run.engine,
        at: run.started_at,
        status: run.status,
    }));
    if (props.request) {
        rows.push({ id: `req-${props.request.id}`, from: 'You', to: 'Ghost', text: props.request.title, at: props.request.created_at });
    }
    return rows;
});

const dot = (s) => ({ running: 'bg-sky-400', succeeded: 'bg-emerald-400', failed: 'bg-rose-500' })[s] ?? 'bg-indigo-400';
</script>

<template>
    <section class="flex min-h-0 flex-1 flex-col rounded-xl border border-slate-800 bg-slate-900/70">
        <header class="flex items-center gap-2 px-4 pt-3 pb-2 text-sm font-semibold text-white">
            <span class="size-2 rounded-full bg-emerald-400" />Live activity
        </header>
        <ol class="min-h-0 flex-1 space-y-3 overflow-y-auto px-4 pb-4">
            <li v-for="item in items" :key="item.id" class="flex gap-3">
                <span class="mt-1.5 size-2 shrink-0 rounded-full" :class="dot(item.status)" />
                <div class="min-w-0 flex-1">
                    <div class="flex items-start justify-between gap-2">
                        <span class="text-sm font-medium text-slate-100">{{ item.from }} → {{ item.to }}</span>
                        <span class="shrink-0 font-mono text-[11px] text-slate-500">{{ time(item.at) }}</span>
                    </div>
                    <div class="truncate text-sm text-slate-400" :title="item.text">{{ item.text }}</div>
                    <span v-if="item.engine" class="mt-1 inline-block rounded border border-slate-700 px-1.5 text-[11px] text-slate-400">{{ item.engine }}</span>
                </div>
            </li>
            <li v-if="!items.length" class="text-sm text-slate-500">Nothing yet. Send Ghost a request below.</li>
        </ol>
    </section>
</template>
