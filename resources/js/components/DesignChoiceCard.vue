<script setup>
import { computed, ref } from 'vue';

// New projects: pick one of your saved UI templates, or let the agents design it.
const props = defineProps({
    approval: { type: Object, required: true },
    decide: { type: Function, required: true },
});
defineEmits(['close']);

const options = computed(() => props.approval.payload?.options ?? []);
const picked = ref(null);
const busy = ref(false);
const error = ref('');
const imageUrl = (name) => `/api/templates/images/${name}`;

async function choose() {
    if (!picked.value) return;
    busy.value = true;
    error.value = '';
    try {
        await props.decide({ approved: true, feedback: null, extra: { ui_template: picked.value } });
    } catch (e) {
        error.value = e.message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div role="dialog" aria-modal="true" aria-label="Choose a UI design" style="position: fixed; inset: 0; z-index: 50; display: grid; place-items: center; padding: 24px; background: color-mix(in srgb, var(--bg) 70%, transparent)" @click.self="$emit('close')">
        <div class="card" style="width: 100%; max-width: 860px; max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 20px 60px rgba(0, 0, 0, 0.45)">
            <header style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 14px 18px; border-bottom: 1px solid var(--border)">
                <div>
                    <div class="lbl" style="color: var(--amber)">New project</div>
                    <h2 style="margin: 2px 0 0; font-size: 16px">Choose a UI design</h2>
                    <div style="font-size: 12px; color: var(--muted); margin-top: 4px">The Architect, DevOps and Frontend Developer build on the design you pick, and the Code Reviewer checks screens against it. You can change it later in Memory → Templates.</div>
                </div>
                <button type="button" class="btn" style="min-height: 32px" @click="$emit('close')">Close</button>
            </header>

            <div role="radiogroup" aria-label="UI designs" style="flex: 1 1 auto; min-height: 0; overflow: auto; padding: 16px 18px; display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 12px; align-content: start">
                <button
                    v-for="o in options"
                    :key="o.code"
                    type="button"
                    role="radio"
                    :aria-checked="picked === o.code"
                    :style="{ font: 'inherit', textAlign: 'left', cursor: 'pointer', padding: 0, borderRadius: '12px', overflow: 'hidden', background: 'var(--panel2)', color: 'var(--text)', border: `2px solid ${picked === o.code ? 'var(--accent)' : 'var(--border)'}`, boxShadow: picked === o.code ? '0 0 0 4px color-mix(in srgb, var(--accent) 18%, transparent)' : 'none', display: 'flex', flexDirection: 'column' }"
                    @click="picked = o.code"
                    @dblclick="picked = o.code; choose()"
                >
                    <img v-if="o.images.length" :src="imageUrl(o.images[0])" :alt="`${o.name} preview`" style="width: 100%; height: 130px; object-fit: cover; display: block; border-bottom: 1px solid var(--border)" />
                    <div v-else aria-hidden="true" style="height: 130px; display: grid; place-items: center; border-bottom: 1px solid var(--border); background: linear-gradient(135deg, color-mix(in srgb, var(--accent) 22%, var(--panel)), var(--panel))">
                        <span class="mono" style="font-size: 20px; font-weight: 700">{{ o.code }}</span>
                    </div>
                    <div style="padding: 10px 12px 12px; display: flex; flex-direction: column; gap: 4px">
                        <div style="display: flex; justify-content: space-between; gap: 8px; align-items: center">
                            <span style="font-weight: 600; font-size: 13.5px">{{ o.name }}</span>
                            <span class="chip mono" style="font-size: 11px">{{ o.code }}</span>
                        </div>
                        <div style="font-size: 12px; color: var(--muted); display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden">{{ o.excerpt || `${o.images.length} reference image${o.images.length === 1 ? '' : 's'}` }}</div>
                    </div>
                </button>

                <button
                    type="button"
                    role="radio"
                    :aria-checked="picked === 'auto'"
                    :style="{ font: 'inherit', textAlign: 'left', cursor: 'pointer', padding: 0, borderRadius: '12px', overflow: 'hidden', background: 'var(--panel2)', color: 'var(--text)', border: `2px ${picked === 'auto' ? 'solid var(--accent)' : 'dashed var(--border)'}`, boxShadow: picked === 'auto' ? '0 0 0 4px color-mix(in srgb, var(--accent) 18%, transparent)' : 'none', display: 'flex', flexDirection: 'column' }"
                    @click="picked = 'auto'"
                    @dblclick="picked = 'auto'; choose()"
                >
                    <div aria-hidden="true" style="height: 130px; display: grid; place-items: center; border-bottom: 1px solid var(--border)">
                        <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l1.8 5.6L19.5 9.5l-5.7 1.9L12 17l-1.8-5.6L4.5 9.5l5.7-1.9zM19 15l.9 2.6 2.6.9-2.6.9L19 22l-.9-2.6-2.6-.9 2.6-.9z" /></svg>
                    </div>
                    <div style="padding: 10px 12px 12px; display: flex; flex-direction: column; gap: 4px">
                        <span style="font-weight: 600; font-size: 13.5px">Let Ghost decide</span>
                        <div style="font-size: 12px; color: var(--muted)">None of these fit. The agents design the UI themselves and keep to it on every screen.</div>
                    </div>
                </button>
            </div>

            <footer style="display: flex; gap: 8px; align-items: center; justify-content: flex-end; flex-wrap: wrap; padding: 14px 18px; border-top: 1px solid var(--border)">
                <p v-if="error" role="alert" style="margin: 0 auto 0 0; color: var(--red); font-size: 13px">{{ error }}</p>
                <span v-else style="margin-right: auto; font-size: 12px; color: var(--muted)">{{ picked ? '' : 'Click a design to choose it.' }}</span>
                <button class="btn" type="button" :disabled="busy" @click="$emit('close')">Later</button>
                <button class="btn btn-p" type="button" :disabled="busy || !picked" @click="choose">{{ picked === 'auto' ? 'Let Ghost decide' : picked ? `Use ${picked}` : 'Choose' }}</button>
            </footer>
        </div>
    </div>
</template>
