<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { stepElapsed } from '../lib/format';

/**
 * The run's stages in order. Click one to see its log (or, for an approval gate, what was asked).
 * On Tuning the same strip shows the flow before any run (bare: inside another card; dim: steps not picked).
 * Below them, an arrow from each check back to the stage that gets the work when the check fails.
 */
const props = defineProps({
    cards: { type: Array, required: true },
    selected: { type: String, default: null },
    now: { type: Number, default: 0 },
    bare: { type: Boolean, default: false },
    returns: { type: Array, default: () => [] }, // from returnArrows()
});
defineEmits(['select']);

const CARD = 196;
const GAP = 38; // the arrow between two cards
const LANE = 26;
const center = (key) => props.cards.findIndex((c) => c.key === key) * (CARD + GAP) + CARD / 2;

// One lane per return arrow, the shortest on top; arrows into the same stage land side by side, so none cross.
const lanes = computed(() => {
    const landed = {};
    return props.returns
        .map((r) => ({ ...r, x1: center(r.from), x2: center(r.to) }))
        .sort((a, b) => a.x1 - a.x2 - (b.x1 - b.x2))
        .map((r, i) => {
            const n = (landed[r.to] = (landed[r.to] ?? 0) + 1);
            const x2 = r.x2 - (n - 1) * 16;
            const y = 18 + i * LANE;
            const text = r.active ? 'Fixing now' : r.count ? `Sent back ${r.count}×` : 'If it fails';
            return {
                ...r, x2, y, text,
                d: `M${r.x1} 2 V${y - 8} Q${r.x1} ${y} ${r.x1 - 8} ${y} H${x2 + 8} Q${x2} ${y} ${x2} ${y - 8} V5`,
                head: `M${x2 - 4} 9 L${x2} 4 L${x2 + 4} 9`,
                mid: (r.x1 + r.x2) / 2,
                w: text.length * 6.4 + 14,
                color: r.active || r.count ? 'var(--amber)' : 'var(--muted)',
                say: `${r.fromTitle} goes back to ${r.toTitle} when it fails${r.count ? `; it did ${r.count} time${r.count === 1 ? '' : 's'}` : ''}${r.active ? ', and it is being fixed now' : ''}.`,
            };
        });
});
const width = computed(() => props.cards.length * (CARD + GAP) - GAP);
const height = computed(() => 18 + lanes.value.length * LANE);

// Keep the selected stage in view inside the strip, without moving the page.
const strip = ref(null);
watch(
    () => [props.selected, props.cards.length],
    async () => {
        await nextTick();
        const card = strip.value?.querySelector('[aria-pressed="true"]');
        if (!card) return;
        const s = strip.value.getBoundingClientRect();
        const c = card.getBoundingClientRect();
        if (c.left < s.left || c.right > s.right) strip.value.scrollLeft += c.left - s.left - (s.width - c.width) / 2;
    },
    { immediate: true },
);
</script>

<template>
    <section :class="{ card: !bare }" aria-label="Pipeline" :style="{ padding: bare ? 0 : '18px 18px 8px', minWidth: 0 }">
        <div ref="strip" class="aiw-scroll" style="overflow-x: auto; padding-bottom: 12px">
            <div style="display: flex; align-items: stretch; min-width: max-content">
                <template v-for="(c, i) in cards" :key="c.key">
                    <button
                        type="button"
                        :aria-pressed="selected === c.key"
                        :style="{ font: 'inherit', textAlign: 'left', cursor: 'pointer', width: '196px', boxSizing: 'border-box', padding: '12px', borderRadius: '12px', background: 'var(--panel2)', color: 'var(--text)', border: `2px solid ${selected === c.key ? 'var(--accent)' : 'transparent'}`, display: 'flex', flexDirection: 'column', gap: '8px', opacity: c.dim ? 0.45 : c.status === 'queued' ? 0.65 : 1 }"
                        @click="$emit('select', c)"
                    >
                        <span style="display: flex; justify-content: space-between; align-items: center; gap: 6px">
                            <span :style="{ fontSize: '11px', fontWeight: 700, color: c.sColor, display: 'inline-flex', alignItems: 'center', gap: '5px', textTransform: 'uppercase', letterSpacing: '.04em' }"><span class="dot" :style="{ background: c.sColor }" />{{ c.sLabel }}</span>
                            <span class="mono" style="font-size: 11px; color: var(--muted)" :title="c.status === 'running' ? 'Time on this step' : 'Step took'">{{ c.last ? stepElapsed(c.last, now) : '' }}</span>
                        </span>
                        <span style="font-weight: 600">{{ c.agent }}</span>
                        <span style="font-size: 12px; color: var(--muted)">{{ c.kind === 'gate' ? c.title : `${c.title} · ${c.engine}` }}</span>
                        <span class="mono" style="font-size: 11px; color: var(--muted); overflow-wrap: anywhere">→ {{ c.artifact }}</span>
                        <span v-if="c.showBar" style="display: block; height: 4px; background: var(--border); border-radius: 4px; overflow: hidden">
                            <span :class="{ spin: c.status === 'running' && c.pct === 50 }" :style="{ display: 'block', height: '4px', width: `${c.pct}%`, background: c.sColor }" />
                        </span>
                    </button>
                    <span v-if="i < cards.length - 1" aria-hidden="true" style="display: flex; align-items: center; padding: 0 6px; color: var(--muted)">
                        <svg width="26" height="14" viewBox="0 0 26 14" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M1 7h22M18 2l5 5-5 5" /></svg>
                    </span>
                </template>
            </div>
            <svg v-if="lanes.length" :width="width" :height="height" :viewBox="`0 0 ${width} ${height}`" role="img" :aria-label="lanes.map((l) => l.say).join(' ')" style="display: block">
                <g v-for="l in lanes" :key="l.from" fill="none" :stroke="l.color" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                    <title>{{ l.say }}</title>
                    <path :d="l.d" :stroke-dasharray="l.count && !l.active ? null : '5 5'" :class="{ flow: l.active }" />
                    <path :d="l.head" />
                    <rect :x="l.mid - l.w / 2" :y="l.y - 9" :width="l.w" height="18" fill="var(--panel)" stroke="none" />
                    <text :x="l.mid" :y="l.y + 4" text-anchor="middle" stroke="none" :fill="l.color" font-size="11.5" font-weight="600">{{ l.text }}</text>
                </g>
            </svg>
        </div>
    </section>
</template>

<style scoped>
.flow { animation: flow 0.8s linear infinite; }
@keyframes flow { to { stroke-dashoffset: -10; } }
@media (prefers-reduced-motion: reduce) { .flow { animation: none; } }
</style>
