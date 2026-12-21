<script setup>
import { computed } from 'vue';
import { KIND_COLORS } from '../lib/agents';
import { time } from '../lib/format';
import MarkdownText from './MarkdownText.vue';

const props = defineProps({
    handoffs: { type: Array, required: true },
    names: { type: Object, required: true },
    limit: { type: Number, default: 30 },
});

const label = (k) => (k === 'you' ? 'You' : k === 'ghost' ? 'Ghost' : (props.names[k] ?? k));

const feed = computed(() =>
    [...props.handoffs]
        .reverse()
        .slice(0, props.limit)
        .map((h, i) => ({ ...h, fromName: label(h.from), toName: label(h.to), color: KIND_COLORS[h.kind], opacity: i === 0 ? 1 : Math.max(0.45, 1 - i * 0.09) })),
);
</script>

<template>
    <div v-for="(f, i) in feed" :key="i" class="tl" :style="{ display: 'flex', gap: '10px', alignItems: 'flex-start', opacity: f.opacity }">
        <span class="dot" :style="{ background: f.color, marginTop: '5px', boxShadow: `0 0 0 3px color-mix(in srgb, ${f.color} 22%, transparent)`, position: 'relative', zIndex: 1 }" />
        <div style="flex-grow: 1; min-width: 0">
            <div style="display: flex; justify-content: space-between; gap: 8px; font-size: 12px">
                <span style="font-weight: 600">{{ f.fromName }} <span style="color: var(--muted)">→</span> {{ f.toName }}</span>
                <span class="mono" style="font-size: 11px; color: var(--muted)">{{ time(f.at) }}</span>
            </div>
            <div style="font-size: 13px; color: var(--muted); overflow-wrap: anywhere">{{ f.text }}</div>
            <div v-if="f.detail" style="margin-top: 6px; padding: 10px 12px; border-radius: 8px; background: var(--panel2); color: var(--text); max-height: 320px; overflow: auto; scrollbar-width: thin"><MarkdownText :text="f.detail" /></div>
            <span v-if="f.engine" class="chip" style="font-size: 11px; margin-top: 4px; padding: 0 7px">{{ f.engine }}</span>
        </div>
    </div>
    <div v-if="!feed.length" style="font-size: 13px; color: var(--muted)">No handoffs yet. Send Ghost a request and every handoff between agents shows up here.</div>
</template>
