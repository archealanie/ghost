<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue';

// A pill-shaped dropdown: shows "Label value ▾", opens a menu of options with a short hint
// each, a check on the chosen one, and optional actions (e.g. "Onboard a folder…") below.
const props = defineProps({
    label: { type: String, required: true },
    modelValue: { type: [String, Number], default: null },
    options: { type: Array, required: true }, // [{ value, label, hint? }]
    actions: { type: Array, default: () => [] }, // [{ value, label }], emitted as 'action'
    accent: { type: Boolean, default: false },
    placeholder: { type: String, default: 'Choose…' },
});
const emit = defineEmits(['update:modelValue', 'action']);

const id = useId();
const open = ref(false);
const up = ref(false);
const active = ref(0);
const root = ref(null);
const button = ref(null);
const list = ref(null);

const items = computed(() => [
    ...props.options.map((o) => ({ ...o, kind: 'option' })),
    ...props.actions.map((a) => ({ ...a, kind: 'action' })),
]);
const current = computed(() => props.options.find((o) => o.value === props.modelValue) ?? null);
const optionId = (i) => `${id}-opt-${i}`;

function onOutside(e) {
    if (!root.value?.contains(e.target)) close(false);
}

async function show() {
    if (open.value) return;
    const at = items.value.findIndex((i) => i.kind === 'option' && i.value === props.modelValue);
    active.value = at >= 0 ? at : 0;
    // Open upward when there is not enough room below (the composer sits low on the page).
    const rect = button.value.getBoundingClientRect();
    up.value = window.innerHeight - rect.bottom < Math.min(360, items.value.length * 52 + 16);
    open.value = true;
    document.addEventListener('pointerdown', onOutside);
    await nextTick();
    list.value?.focus();
}

function close(refocus = true) {
    if (!open.value) return;
    open.value = false;
    document.removeEventListener('pointerdown', onOutside);
    if (refocus) button.value?.focus();
}

function choose(i) {
    const item = items.value[i];
    if (!item) return;
    close();
    if (item.kind === 'action') emit('action', item.value);
    else if (item.value !== props.modelValue) emit('update:modelValue', item.value);
}

function onButtonKey(e) {
    if (['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(e.key)) {
        e.preventDefault();
        show();
    }
}

function onListKey(e) {
    const n = items.value.length;
    if (e.key === 'ArrowDown') active.value = (active.value + 1) % n;
    else if (e.key === 'ArrowUp') active.value = (active.value - 1 + n) % n;
    else if (e.key === 'Home') active.value = 0;
    else if (e.key === 'End') active.value = n - 1;
    else if (e.key === 'Enter' || e.key === ' ') choose(active.value);
    else if (e.key === 'Escape') close();
    else if (e.key === 'Tab') return close(false);
    else return;
    e.preventDefault();
    nextTick(() => document.getElementById(optionId(active.value))?.scrollIntoView({ block: 'nearest' }));
}

onBeforeUnmount(() => document.removeEventListener('pointerdown', onOutside));
</script>

<template>
    <div ref="root" class="ps">
        <button
            ref="button"
            type="button"
            class="ps-btn"
            :class="{ 'ps-accent': accent, 'ps-open': open }"
            aria-haspopup="listbox"
            :aria-expanded="open"
            :aria-controls="`${id}-list`"
            @click="open ? close() : show()"
            @keydown="onButtonKey"
        >
            <span class="ps-label">{{ label }}</span>
            <span class="ps-value">{{ current?.label ?? placeholder }}</span>
            <svg class="ps-chev" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6" /></svg>
        </button>

        <ul
            v-if="open"
            :id="`${id}-list`"
            ref="list"
            role="listbox"
            tabindex="-1"
            :aria-label="label"
            :aria-activedescendant="optionId(active)"
            class="ps-menu"
            :class="up ? 'ps-up' : 'ps-down'"
            @keydown="onListKey"
        >
            <template v-for="(item, i) in items" :key="`${item.kind}-${item.value}`">
                <li v-if="item.kind === 'action' && (i === 0 || items[i - 1].kind === 'option')" role="presentation" class="ps-sep" />
                <li
                    :id="optionId(i)"
                    role="option"
                    :aria-selected="item.kind === 'option' && item.value === modelValue"
                    class="ps-item"
                    :class="{ 'ps-active': i === active, 'ps-action': item.kind === 'action' }"
                    @pointerenter="active = i"
                    @click="choose(i)"
                >
                    <span class="ps-check" aria-hidden="true">
                        <svg v-if="item.kind === 'option' && item.value === modelValue" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12l5 5L20 7" /></svg>
                        <svg v-else-if="item.kind === 'action'" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M12 5v14M5 12h14" /></svg>
                    </span>
                    <span class="ps-text">
                        <span class="ps-item-label">{{ item.label }}</span>
                        <span v-if="item.hint" class="ps-hint">{{ item.hint }}</span>
                    </span>
                </li>
            </template>
        </ul>
    </div>
</template>

<style scoped>
.ps {
    position: relative;
}
.ps-btn {
    font: inherit;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 34px;
    padding: 0 10px 0 13px;
    border-radius: 999px;
    border: 1px solid var(--border);
    background: var(--panel2);
    color: var(--text);
    cursor: pointer;
    transition: border-color 0.15s, background 0.15s;
}
.ps-btn:hover,
.ps-open {
    border-color: color-mix(in srgb, var(--accent) 55%, var(--border));
}
.ps-btn:focus-visible {
    outline: 2px solid var(--accent);
    outline-offset: 2px;
}
.ps-label {
    font-size: 12px;
    color: var(--muted);
}
.ps-value {
    font-size: 12.5px;
    font-weight: 600;
    max-width: 200px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.ps-chev {
    color: var(--muted);
    transition: transform 0.15s;
}
.ps-open .ps-chev {
    transform: rotate(180deg);
}
.ps-accent {
    background: color-mix(in srgb, var(--accent) 16%, var(--panel2));
    border-color: color-mix(in srgb, var(--accent) 60%, var(--border));
}
.ps-accent .ps-value,
.ps-accent .ps-chev {
    color: var(--accent);
}
.ps-menu {
    position: absolute;
    left: 0;
    z-index: 40;
    min-width: 260px;
    max-width: 340px;
    max-height: 360px;
    overflow-y: auto;
    margin: 0;
    padding: 6px;
    list-style: none;
    border-radius: 12px;
    border: 1px solid var(--border);
    background: var(--panel);
    box-shadow: 0 16px 40px rgba(0, 0, 0, 0.45);
    outline: none;
}
.ps-down {
    top: calc(100% + 6px);
}
.ps-up {
    bottom: calc(100% + 6px);
}
.ps-item {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    padding: 8px 10px 8px 8px;
    border-radius: 8px;
    cursor: pointer;
}
.ps-active {
    background: color-mix(in srgb, var(--accent) 14%, transparent);
}
.ps-check {
    flex: none;
    width: 16px;
    height: 18px;
    display: grid;
    place-items: center;
    color: var(--accent);
}
.ps-text {
    display: flex;
    flex-direction: column;
    gap: 1px;
    min-width: 0;
}
.ps-item-label {
    font-size: 13px;
    font-weight: 600;
    color: var(--text);
}
.ps-hint {
    font-size: 11.5px;
    color: var(--muted);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.ps-action .ps-item-label {
    color: var(--accent);
}
.ps-sep {
    height: 1px;
    margin: 6px 4px;
    background: var(--border);
}
</style>
