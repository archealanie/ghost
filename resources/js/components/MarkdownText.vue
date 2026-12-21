<script setup>
import { computed, h } from 'vue';
import { parse } from '../lib/markdown';

const props = defineProps({ text: { type: String, default: '' } });

const tree = computed(() => parse(props.text));

const spans = (parts) =>
    parts.map((p) => {
        if (typeof p === 'string') return p;
        if (p.type === 'code') return h('code', p.text);
        if (p.type === 'b') return h('strong', spans(p.parts));
        if (p.type === 'i') return h('em', spans(p.parts));
        return h('a', { href: p.href, target: '_blank', rel: 'noopener noreferrer' }, spans(p.parts));
    });

const block = (b) => {
    switch (b.type) {
        case 'h':
            return h('div', { class: ['md-h', b.level <= 2 && 'md-h-big'], role: 'heading', 'aria-level': Math.min(6, b.level + 2) }, spans(b.parts));
        case 'code':
            return h('pre', h('code', b.text));
        case 'hr':
            return h('hr');
        case 'quote':
            return h('blockquote', b.blocks.map(block));
        case 'list':
            return h(b.ordered ? 'ol' : 'ul', { start: b.start, class: { 'md-loose': b.loose } }, b.items.map((i) => h('li', i.map(block))));
        case 'table':
            return h('div', { class: 'md-table' }, h('table', [h('thead', h('tr', b.head.map((c) => h('th', spans(c))))), h('tbody', b.rows.map((r) => h('tr', r.map((c) => h('td', spans(c))))))]));
        default:
            return h('p', spans(b.parts));
    }
};
const Body = () => h('div', { class: 'md' }, tree.value.map(block));
</script>

<template>
    <Body />
</template>

<style>
.md { min-width: 0; font-size: 13px; line-height: 1.55; overflow-wrap: anywhere; display: flex; flex-direction: column; gap: 8px; }
.md p { margin: 0; white-space: pre-line; }
.md .md-h { font-weight: 700; margin-top: 4px; }
.md .md-h-big { font-size: 14px; }
.md > .md-h:first-child { margin-top: 0; }
.md ul, .md ol { margin: 0; padding-left: 20px; display: flex; flex-direction: column; gap: 4px; }
.md ul { list-style: disc; }
.md ul ul { list-style: circle; }
.md ol { list-style: decimal; }
.md .md-loose { gap: 8px; }
.md li::marker { color: var(--muted); }
.md li > * + * { margin-top: 4px; }
.md code { font-family: 'JetBrains Mono', ui-monospace, monospace; font-size: 0.92em; padding: 1px 5px; border-radius: 5px; background: color-mix(in srgb, var(--muted) 18%, transparent); }
.md pre { margin: 0; padding: 8px 10px; border-radius: 8px; border: 1px solid var(--border); background: var(--code); overflow-x: auto; line-height: 1.5; }
.md pre code { padding: 0; background: none; white-space: pre; overflow-wrap: normal; }
.md blockquote { margin: 0; padding-left: 10px; border-left: 3px solid var(--border); color: var(--muted); display: flex; flex-direction: column; gap: 6px; }
.md hr { width: 100%; margin: 2px 0; border: 0; border-top: 1px solid var(--border); }
.md .md-table { overflow-x: auto; }
.md table { border-collapse: collapse; }
.md th, .md td { padding: 4px 10px; border: 1px solid var(--border); text-align: left; vertical-align: top; overflow-wrap: normal; }
.md th { font-weight: 600; background: var(--panel2); }
</style>
