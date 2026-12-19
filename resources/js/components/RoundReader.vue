<script setup>
import { onMounted, ref } from 'vue';
import { api } from '../lib/api';
import StreamEvents from './StreamEvents.vue';

// Read one review round: its final output and what the agent did, loaded only when opened.
const props = defineProps({
    // { id, n, title, engine, v, text, color }
    round: { type: Object, required: true },
});
const emit = defineEmits(['close']);

const output = ref(null);
const events = ref(null);
const error = ref('');

onMounted(async () => {
    try {
        const data = await api.get(`/runs/${props.round.id}`);
        output.value = data.run?.output ?? '';
        events.value = data.events ?? [];
    } catch (e) {
        error.value = e.message;
    }
});
</script>

<template>
    <div role="dialog" aria-modal="true" :aria-label="`${round.title} round ${round.n}`" style="position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent)" @click.self="emit('close')" @keydown.esc="emit('close')">
        <div class="card" style="width: 100%; max-width: 820px; max-height: 85vh; display: flex; flex-direction: column; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45)">
            <header style="display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--border)">
                <div>
                    <div class="lbl" :style="{ color: round.color }">Round {{ round.n }} · {{ round.text }}</div>
                    <h2 style="margin: 2px 0 0; font-size: 16px">{{ round.title }} <span style="font-size: 12px; font-weight: 500; color: var(--muted)">{{ round.engine }}</span></h2>
                </div>
                <button type="button" class="btn" style="min-height: 32px" @click="emit('close')">Close</button>
            </header>
            <div class="aiw-scroll" style="flex: 1 1 auto; min-height: 0; overflow: auto; display: flex; flex-direction: column">
                <p v-if="error" style="margin: 0; padding: 16px 18px; color: var(--red); font-size: 12px">{{ error }}</p>
                <p v-else-if="output === null" style="margin: 0; padding: 16px 18px; color: var(--muted); font-size: 12px">Loading…</p>
                <template v-else>
                    <pre v-if="output" class="mono" style="margin: 0; padding: 16px 18px; font-size: 12.5px; line-height: 1.55; white-space: pre-wrap; background: var(--code)">{{ output }}</pre>
                    <div style="padding: 14px 18px 20px; display: flex; flex-direction: column; gap: 10px; border-top: 1px solid var(--border)">
                        <div class="lbl">{{ round.v === 'stopped' ? 'What it did before you stopped it' : round.v === 'failed' ? 'What it did before it failed' : 'What it did' }}</div>
                        <p v-if="!events.length" style="margin: 0; color: var(--muted); font-size: 12px">No activity was recorded for this round.</p>
                        <StreamEvents v-else :events="events" />
                    </div>
                </template>
            </div>
        </div>
    </div>
</template>
