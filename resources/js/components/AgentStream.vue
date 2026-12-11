<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { ENGINE_LABELS, tokens, time } from '../lib/format';
import StatusLight from './StatusLight.vue';

const props = defineProps({
    run: { type: Object, default: null },
    events: { type: Array, required: true },
});

const scroller = ref(null);
const follow = ref(true);

const toolCalls = computed(() => props.events.filter((e) => ['command', 'tool', 'diff'].includes(e.type)).length);
const usage = computed(() => {
    const last = [...props.events].reverse().find((e) => e.type === 'usage');
    return last ? last.payload.tokens_in + last.payload.tokens_out : (props.run?.tokens_in ?? 0) + (props.run?.tokens_out ?? 0);
});
const runStatus = computed(() => ({ running: 'working', succeeded: 'done', failed: 'failed' })[props.run?.status] ?? 'idle');

function onScroll() {
    const el = scroller.value;
    follow.value = el.scrollHeight - el.scrollTop - el.clientHeight < 40;
}

watch(
    () => props.events.length,
    async () => {
        if (!follow.value) return;
        await nextTick();
        scroller.value && (scroller.value.scrollTop = scroller.value.scrollHeight);
    },
);
</script>

<template>
    <section class="rounded-xl border border-slate-800 bg-slate-900/70">
        <header class="flex flex-wrap items-center gap-3 border-b border-slate-800 px-4 py-2.5 text-sm">
            <StatusLight :status="runStatus" />
            <span class="font-semibold text-white">{{ run?.agent_name ?? 'AI working now' }}</span>
            <span v-if="run" class="rounded border border-slate-700 px-1.5 text-xs text-slate-400">{{ ENGINE_LABELS[run.engine] ?? run.engine }}</span>
            <span v-if="run" class="text-slate-500">{{ run.step }}</span>
            <span class="ml-auto font-mono text-xs text-slate-500">{{ tokens(usage) }} tokens · {{ toolCalls }} tool calls</span>
        </header>

        <div ref="scroller" class="max-h-[420px] min-h-[140px] space-y-2 overflow-y-auto px-4 py-3 text-sm" @scroll="onScroll">
            <p v-if="!events.length" class="text-slate-500">When an agent is working, you'll see its messages, commands and file changes here as they happen.</p>

            <div v-for="e in events" :key="e.id" class="grid grid-cols-[64px_1fr] gap-3">
                <span class="pt-0.5 font-mono text-[11px] text-slate-500">{{ time(e.created_at) }}</span>

                <div v-if="e.type === 'message'" class="whitespace-pre-wrap text-slate-200">
                    <span class="font-medium text-indigo-300">{{ e.agent_name }}</span> {{ e.payload.text }}
                </div>

                <div v-else-if="e.type === 'command'" class="overflow-hidden rounded-md border border-slate-800 bg-slate-950 font-mono text-xs">
                    <div class="flex items-center justify-between px-3 py-1.5 text-slate-300">
                        <span class="truncate"><span class="text-emerald-400">$</span> {{ e.payload.command }}</span>
                        <span v-if="e.payload.exit_code != null" :class="e.payload.exit_code === 0 ? 'text-emerald-400' : 'text-rose-400'">exit {{ e.payload.exit_code }}</span>
                    </div>
                    <pre v-if="e.payload.output" class="max-h-40 overflow-auto border-t border-slate-800 px-3 py-2 whitespace-pre-wrap text-slate-400">{{ e.payload.output }}</pre>
                </div>

                <div v-else-if="e.type === 'diff'" class="rounded-md border border-emerald-900/60 bg-emerald-950/30 px-3 py-1.5 font-mono text-xs text-emerald-300">
                    <div v-for="f in e.payload.files" :key="f.path">{{ f.kind }} {{ f.path }}</div>
                </div>

                <div v-else-if="e.type === 'tool'" class="flex items-center gap-2 text-slate-400">
                    <span class="rounded bg-indigo-500/20 px-1.5 text-xs text-indigo-300">{{ e.payload.name }}</span>
                    <span class="truncate font-mono text-xs">{{ e.payload.input }}</span>
                </div>

                <div v-else-if="e.type === 'error'" class="text-rose-400">{{ e.payload.text }}</div>
                <div v-else-if="e.type === 'usage'" class="text-xs text-slate-500">{{ tokens(e.payload.tokens_in) }} in · {{ tokens(e.payload.tokens_out) }} out</div>
                <div v-else class="text-xs text-slate-500">{{ e.payload.text ?? e.type }}</div>
            </div>
        </div>
    </section>
</template>
