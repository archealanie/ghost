<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { KIND_COLORS, PHASES, pill, tone } from '../../lib/agents';

const props = defineProps({
    names: { type: Object, required: true }, // key -> display name
    status: { type: Object, required: true }, // key -> status word
    outputs: { type: Object, required: true }, // id -> 'Pending' | 'In progress' | 'Ready' | 'Failed' | 'Skipped'
    handoffs: { type: Array, required: true },
    // Handoffs animate only while one request stays on screen; loading or switching requests just draws the trails.
    requestId: { type: Number, default: null },
    hubStatus: { type: String, default: 'ready' },
    selected: { type: String, default: null },
    youLit: { type: Boolean, default: false },
    git: { type: Boolean, default: true }, // git suggestions on: first output is PR text to copy, else just the result
});
const emit = defineEmits(['pick']);

const SOURCES = [
    ['you', 'Your request', 70, 'M4 4h16v12H8l-4 4z'],
    ['issues', 'Issues', 145, 'M12 8v5M12 16h.01M10.3 3.9L2 18a2 2 0 0 0 1.7 3h16.6a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z'],
    ['repo', 'Git repository', 220, 'M6 3v12M18 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6M6 21a3 3 0 1 0 0-6 3 3 0 0 0 0 6M18 9a9 9 0 0 1-9 9'],
    ['mem', '.aiw memory', 295, 'M6 3h9l3 3v15H6zM9 10h6M9 14h6'],
    ['docs', 'Specs', 370, 'M4 19.5A2.5 2.5 0 0 1 6.5 17H20V3H6.5A2.5 2.5 0 0 0 4 5.5zM8 7h8'],
];
const OUTPUTS = [
    ['pr', 'Pull request', 80, 'M6 3v12M18 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6M6 21a3 3 0 1 0 0-6 3 3 0 0 0 0 6M18 9a9 9 0 0 1-9 9'],
    ['adr', 'Architecture', 155, 'M3 21h18M5 21V9l7-5 7 5v12M9 21v-6h6v6'],
    ['test', 'Test report', 230, 'M9 11l3 3L22 4M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11'],
    ['secr', 'Security report', 305, 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z'],
    ['docs', 'Docs', 380, 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6'],
];
const RESULT = ['Result', 'M20 6L9 17l-5-5'];
const OUT_MAP = [[0, 1], [1, 0], [2, 2], [2, 3], [3, 4]]; // phase index -> output index

// The drawing is laid out on a 1000 x 430 board. The stage grows with the card, so every vertical
// position and the phase rows are a share of the board's height: boxes and wires stretch together.
const BOARD = 430;
const py = (y, of = BOARD) => `${(y / of) * 100}%`;
const HEAD = 26; // phase title
const ROW = 20; // one agent

const rowY = {};
PHASES.forEach((p) => p.keys.forEach((k, i) => (rowY[k] = p.top + 36 + 20 * i)));

const wire = (a, b, color, op) => {
    const m = (a[0] + b[0]) / 2;
    return { d: `M ${a.join(' ')} C ${m} ${a[1]}, ${m} ${b[1]}, ${b.join(' ')}`, color, op };
};

const wires = computed(() => {
    const w = [];
    SOURCES.forEach(([, , y]) => w.push(wire([190, y], [330, 216], 'var(--accent)', 0.35)));
    PHASES.forEach((p) => w.push(wire([330, 216], [470, p.top + 17 + 10 * p.keys.length], p.color, 0.45)));
    OUT_MAP.forEach(([pi, oi]) => {
        const p = PHASES[pi];
        w.push(wire([720, p.top + 17 + 10 * p.keys.length], [790, OUTPUTS[oi][2]], p.color, 0.45));
    });
    return w;
});

// Lights an agent and its phase: working, waiting on you or failed. Skipped agents will not run, so they stay dark.
const LIVE = (s) => Boolean(s) && !['idle', 'done', 'skipped'].includes(s);

const phases = computed(() =>
    PHASES.map((p) => {
        const active = p.keys.filter((k) => ['working', 'advising'].includes(props.status[k])).length;
        const lit = p.keys.some((k) => LIVE(props.status[k])) || (flight.value && [flight.value.from, flight.value.to].some((k) => p.keys.includes(k)));
        return {
            ...p,
            count: active ? `${active} active` : '',
            countColor: active ? 'var(--green)' : 'var(--muted)',
            border: lit ? p.color : 'var(--border)',
            glow: lit ? `0 0 0 1px ${p.color}, 0 0 28px color-mix(in srgb, ${p.color} 30%, transparent)` : 'none',
            h: HEAD + ROW * p.keys.length + 8,
            rows: p.keys.map((k) => {
                const s = props.status[k] ?? 'idle';
                const c = tone(s);
                const live = LIVE(s);
                return {
                    key: k,
                    name: props.names[k] ?? k,
                    pill: pill(s),
                    color: c,
                    live,
                    bg: props.selected === k ? 'color-mix(in srgb, var(--accent) 16%, transparent)' : live ? `color-mix(in srgb, ${c} 9%, transparent)` : 'transparent',
                    ledGlow: live ? `0 0 0 2px color-mix(in srgb, ${c} 30%, transparent), 0 0 8px 2px ${c}` : 'none',
                    pillBg: live ? `color-mix(in srgb, ${c} 18%, transparent)` : 'transparent',
                    pillBorder: live ? `color-mix(in srgb, ${c} 55%, transparent)` : 'transparent',
                    pillGlow: live ? `0 0 10px color-mix(in srgb, ${c} 45%, transparent)` : 'none',
                    aria: `${props.names[k] ?? k}, ${s}, show details`,
                    opacity: s === 'skipped' ? 0.4 : 1,
                };
            }),
        };
    }),
);

const outputs = computed(() =>
    OUTPUTS.map(([id, label, y, d]) => {
        if (id === 'pr' && !props.git) [label, d] = RESULT;
        else if (id === 'pr') label = 'PR suggestions';
        const state = props.outputs[id] ?? 'Pending';
        const color = { Ready: 'var(--green)', 'In progress': 'var(--info)', Failed: 'var(--red)' }[state] ?? 'var(--muted)';
        return { id, label, d, top: py(y), state, color, border: state === 'Ready' ? 'color-mix(in srgb, var(--green) 50%, var(--border))' : 'var(--border)' };
    }),
);

/* ---------- animated handoff: a glowing packet with a comet tail rides the curve between two anchors ---------- */
function anchor(id, kind, end) {
    if (id === 'ghost') return [330, 216];
    if (id === 'you') return kind === 'done' && end === 'to' ? [790, 80] : [190, 70];
    return [470, rowY[id] ?? 216];
}
function curve(from, to, kind) {
    const a = anchor(from, kind, 'from');
    const b = anchor(to, kind, 'to');
    let c1, c2;
    if (!['ghost', 'you'].includes(from) && !['ghost', 'you'].includes(to)) {
        c1 = [a[0] - 120, a[1]];
        c2 = [b[0] - 120, b[1]];
    } else {
        const m = (a[0] + b[0]) / 2;
        c1 = [m, a[1]];
        c2 = [m, b[1]];
    }
    return { a, b, c1, c2, d: `M ${a.join(' ')} C ${c1.join(' ')}, ${c2.join(' ')}, ${b.join(' ')}` };
}
const bez = (f, t) => {
    const u = 1 - t;
    const k = [u * u * u, 3 * u * u * t, 3 * u * t * t, t * t * t];
    return [0, 1].map((j) => k[0] * f.a[j] + k[1] * f.c1[j] + k[2] * f.c2[j] + k[3] * f.b[j]);
};

const flight = ref(null);
const progress = ref(0);
const trails = ref([]);
const queue = [];
let raf = null;

function fly(h) {
    const c = curve(h.from, h.to, h.kind);
    flight.value = { ...c, from: h.from, to: h.to, label: h.text, color: KIND_COLORS[h.kind] ?? 'var(--accent)' };
    const t0 = performance.now();
    const step = (now) => {
        const t = Math.min(1, (now - t0) / 1500);
        progress.value = t < 0.5 ? 2 * t * t : 1 - Math.pow(-2 * t + 2, 2) / 2;
        if (t < 1) {
            raf = requestAnimationFrame(step);
            return;
        }
        trails.value = [{ d: c.d, color: flight.value.color }, ...trails.value].slice(0, 3);
        flight.value = null;
        raf = null;
        if (queue.length) setTimeout(() => fly(queue.shift()), 250);
    };
    raf = requestAnimationFrame(step);
}

let seen = null;
let seenRequest;
watch(
    () => [props.requestId, props.handoffs.length],
    ([requestId, len]) => {
        if (seen === null || requestId !== seenRequest) {
            // A request appeared (page load, refresh, another project): show its recent path as
            // trails and animate only what happens from now on, never replay its history.
            seen = len;
            seenRequest = requestId;
            queue.length = 0;
            trails.value = props.handoffs.slice(-3).reverse().map((h) => ({ d: curve(h.from, h.to, h.kind).d, color: KIND_COLORS[h.kind] }));
            return;
        }
        if (len < seen) {
            seen = len;
            trails.value = [];
            return;
        }
        for (const h of props.handoffs.slice(seen, len)) queue.push(h);
        seen = len;
        if (!flight.value && queue.length) fly(queue.shift());
    },
    { immediate: true },
);
onBeforeUnmount(() => raf && cancelAnimationFrame(raf));

const packet = computed(() => {
    const f = flight.value;
    if (!f) return null;
    const [x, y] = bez(f, progress.value);
    const comet = [];
    for (let k = 1; k <= 6; k++) {
        const ek = progress.value - k * 0.014;
        if (ek <= 0) break;
        const [cx, cy] = bez(f, ek);
        comet.push({ left: `${cx / 10}%`, top: py(cy), size: `${Math.max(2, 6 - k * 0.6).toFixed(1)}px`, op: (0.7 - k * 0.1).toFixed(2), color: k % 3 === 0 ? '#F472B6' : k % 2 === 0 ? '#38BDF8' : f.color });
    }
    return { left: `${x / 10}%`, top: py(y), label: f.label, color: f.color, d: f.d, dash: `${progress.value.toFixed(3)} 1`, comet };
});

const trailOps = [0.6, 0.35, 0.18];
</script>

<template>
    <div class="orgwrap" style="margin: 0 12px 12px; border-radius: 12px; flex: 1 1 auto; display: flex; flex-direction: column">
        <div class="stage" style="position: relative; flex: 1 1 var(--stage-h); min-height: var(--stage-h); border-radius: 12px; overflow: hidden">
            <svg viewBox="0 0 1000 430" preserveAspectRatio="none" aria-hidden="true" style="position: absolute; inset: 0; width: 100%; height: 100%">
                <path v-for="(w, i) in wires" :key="`w${i}`" :d="w.d" fill="none" :stroke="w.color" :stroke-opacity="w.op" stroke-width="1.6" vector-effect="non-scaling-stroke" />
                <path v-for="(t, i) in trails" :key="`t${i}`" :d="t.d" fill="none" :stroke="t.color" :stroke-opacity="trailOps[i]" stroke-width="2.2" vector-effect="non-scaling-stroke" />
                <defs>
                    <linearGradient id="aiwBeam" x1="0" y1="0" x2="1" y2="0">
                        <stop offset="0%" stop-color="#38BDF8" /><stop offset="50%" stop-color="#3B9EFF" /><stop offset="100%" stop-color="#F472B6" />
                    </linearGradient>
                </defs>
                <template v-if="packet">
                    <path class="flow" :d="packet.d" fill="none" :stroke="packet.color" stroke-opacity="0.35" stroke-width="1.6" vector-effect="non-scaling-stroke" />
                    <path :d="packet.d" pathLength="1" :stroke-dasharray="packet.dash" fill="none" stroke="url(#aiwBeam)" stroke-width="2" stroke-linecap="round" vector-effect="non-scaling-stroke" style="filter: drop-shadow(0 0 3px #3B9EFF)" />
                </template>
            </svg>

            <div
                v-for="[id, label, y, d] in SOURCES"
                :key="id"
                :style="{ position: 'absolute', left: '1.5%', width: '17.5%', top: py(y), transform: 'translateY(-50%)', height: '38px', boxSizing: 'border-box', display: 'flex', alignItems: 'center', gap: '8px', padding: '0 10px', borderRadius: '9px', background: 'color-mix(in srgb, var(--panel) 85%, transparent)', border: `1px solid ${id === 'you' && youLit ? 'var(--accent)' : 'var(--border)'}` }"
            >
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex: none"><path :d="d" /></svg>
                <div style="font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0">{{ label }}</div>
            </div>

            <div style="position: absolute; transform: translate(-50%, -50%); width: clamp(96px, 16cqw, 150px); height: clamp(96px, 16cqw, 150px)" :style="{ left: '33%', top: py(216) }">
                <div class="spin" style="position: absolute; inset: -14px; border-radius: 50%; border: 1.5px dashed color-mix(in srgb, var(--accent) 55%, transparent)" />
                <div class="hub" style="position: absolute; inset: 0; width: 100%; height: 100%; border-radius: 50%; border: 2px solid var(--accent); background: radial-gradient(circle at 50% 38%, color-mix(in srgb, var(--accent) 34%, var(--panel)), var(--panel) 72%); display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; gap: 4px; padding: 18px; box-sizing: border-box">
                    <div style="font-size: 17px; font-weight: 800; letter-spacing: .12em">GHOST</div>
                    <div style="font-size: 11px; font-weight: 700; color: var(--accent); margin-top: 2px">{{ hubStatus }}</div>
                </div>
            </div>

            <div
                v-for="ph in phases"
                :key="ph.name"
                :style="{ position: 'absolute', left: '47%', width: '25%', top: py(ph.top), height: py(ph.h), boxSizing: 'border-box', borderRadius: '12px', background: 'color-mix(in srgb, var(--panel) 88%, transparent)', border: `1px solid ${ph.border}`, boxShadow: ph.glow, padding: '0 12px' }"
            >
                <div :style="{ height: py(HEAD, ph.h), display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '8px' }">
                    <span :style="{ fontSize: '12px', fontWeight: 800, letterSpacing: '.1em', color: ph.color }">{{ ph.name }}</span>
                    <span :style="{ fontSize: '11px', fontWeight: 600, color: ph.countColor }">{{ ph.count }}</span>
                </div>
                <button
                    v-for="r in ph.rows"
                    :key="r.key"
                    type="button"
                    :aria-label="r.aria"
                    :style="{ font: 'inherit', color: 'var(--text)', background: r.bg, opacity: r.opacity, border: 0, borderRadius: '6px', width: '100%', height: py(ROW, ph.h), padding: '0 6px', display: 'flex', alignItems: 'center', gap: '8px', cursor: 'pointer', textAlign: 'left' }"
                    @click="emit('pick', r.key)"
                >
                    <span :class="r.live ? 'sled' : ''" :style="{ width: '8px', height: '8px', borderRadius: '50%', flex: 'none', background: r.color, boxShadow: r.ledGlow }" />
                    <span style="font-size: 12px; font-weight: 600; flex-grow: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ r.name }}</span>
                    <span :style="{ fontSize: '9.5px', fontWeight: 800, letterSpacing: '.06em', color: r.color, background: r.pillBg, border: `1px solid ${r.pillBorder}`, boxShadow: r.pillGlow, borderRadius: '999px', padding: '1px 7px', lineHeight: '14px' }">{{ r.pill }}</span>
                </button>
            </div>

            <div
                v-for="o in outputs"
                :key="o.id"
                :style="{ position: 'absolute', left: '79%', width: '19.5%', top: o.top, transform: 'translateY(-50%)', height: '44px', boxSizing: 'border-box', display: 'flex', alignItems: 'center', gap: '10px', padding: '0 12px', borderRadius: '10px', background: 'color-mix(in srgb, var(--panel) 85%, transparent)', border: `1px solid ${o.border}` }"
            >
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" :stroke="o.color" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex: none"><path :d="o.d" /></svg>
                <div style="min-width: 0; flex-grow: 1">
                    <div style="font-size: 13px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ o.label }}</div>
                    <div :style="{ fontSize: '11px', color: o.color, fontWeight: 600 }">{{ o.state }}</div>
                </div>
            </div>

            <template v-if="packet">
                <span
                    v-for="(c, i) in packet.comet"
                    :key="`c${i}`"
                    aria-hidden="true"
                    :style="{ position: 'absolute', left: c.left, top: c.top, width: c.size, height: c.size, transform: 'translate(-50%, -50%)', borderRadius: '50%', background: c.color, opacity: c.op, filter: 'blur(1px)', pointerEvents: 'none', zIndex: 2 }"
                />
                <div :style="{ position: 'absolute', left: packet.left, top: packet.top, transform: 'translate(-50%, -50%)', pointerEvents: 'none', zIndex: 3 }">
                    <span class="orb" :style="{ display: 'block', width: '9px', height: '9px', borderRadius: '50%', background: `radial-gradient(circle, #fff 0%, #fff 30%, ${packet.color} 70%)`, boxShadow: `0 0 6px 2px ${packet.color}, 0 0 14px 3px color-mix(in srgb, ${packet.color} 35%, transparent)` }" />
                    <span class="aipill" style="position: absolute; left: 50%; top: 14px; transform: translateX(-50%); display: inline-flex; align-items: center; gap: 4px; font-size: 10.5px; font-weight: 600; white-space: nowrap; max-width: 220px; overflow: hidden; text-overflow: ellipsis; padding: 2px 8px 2px 6px; border-radius: 999px; color: var(--text)">
                        <svg width="10" height="10" viewBox="0 0 24 24" fill="#93C5FD" aria-hidden="true" style="flex: none"><path d="M12 2l1.8 5.6L19.5 9.5l-5.7 1.9L12 17l-1.8-5.6L4.5 9.5l5.7-1.9zM19 15l.9 2.6 2.6.9-2.6.9L19 22l-.9-2.6-2.6-.9 2.6-.9z" /></svg>
                        <span style="overflow: hidden; text-overflow: ellipsis">{{ packet.label }}</span>
                    </span>
                </div>
            </template>
        </div>
    </div>
</template>
