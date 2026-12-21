// A small Markdown reader for what agents write: headings, lists (nested), code, tables, quotes, bold, italic, links.
// It returns plain data, never HTML, so text from an agent can not inject anything into the page.

const FENCE = /^\s*(```+|~~~+)\s*([\w+-]*)/;
const ITEM = /^(\s*)([-*+]|\d{1,3}[.)])\s+(.*)$/;
const HEADING = /^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/;
const RULE = /^\s{0,3}([-*_])(\s*\1){2,}\s*$/;
const TABLE_LINE = /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/;

const indentOf = (line) => line.match(/^\s*/)[0].replace(/\t/g, '    ').length;
const cells = (line) =>
    line
        .trim()
        .replace(/^\||\|$/g, '')
        .split(/(?<!\\)\|/)
        .map((c) => inline(c.trim().replace(/\\\|/g, '|')));

/** Blocks: { type: 'p'|'h'|'code'|'list'|'quote'|'table'|'hr', … }. */
export function parse(text) {
    return blocks(String(text ?? '').replace(/\r\n?/g, '\n').split('\n'));
}

function blocks(lines) {
    const out = [];
    let i = 0;
    while (i < lines.length) {
        const line = lines[i];
        if (!line.trim()) {
            i++;
            continue;
        }

        const fence = line.match(FENCE);
        if (fence) {
            const pad = indentOf(line);
            const code = [];
            i++;
            // A cut-off message may never close its code block: it then runs to the end.
            while (i < lines.length && !closes(lines[i], fence[1])) code.push(lines[i++].replace(new RegExp(`^\\s{0,${pad}}`), ''));
            i++;
            out.push({ type: 'code', text: code.join('\n') });
            continue;
        }

        const heading = line.match(HEADING);
        if (heading) {
            out.push({ type: 'h', level: heading[1].length, parts: inline(heading[2]) });
            i++;
            continue;
        }

        if (RULE.test(line)) {
            out.push({ type: 'hr' });
            i++;
            continue;
        }

        if (/^\s*>/.test(line)) {
            const quote = [];
            while (i < lines.length && /^\s*>/.test(lines[i])) quote.push(lines[i++].replace(/^\s*>\s?/, ''));
            out.push({ type: 'quote', blocks: blocks(quote) });
            continue;
        }

        if (line.includes('|') && lines[i + 1]?.includes('|') && TABLE_LINE.test(lines[i + 1])) {
            const head = cells(line);
            const rows = [];
            i += 2;
            while (i < lines.length && lines[i].trim() && lines[i].includes('|')) rows.push(cells(lines[i++]));
            out.push({ type: 'table', head, rows });
            continue;
        }

        const first = line.match(ITEM);
        if (first) {
            const base = indentOf(line);
            const ordered = /\d/.test(first[2]);
            const items = [];
            let loose = false;
            while (i < lines.length) {
                const item = lines[i].match(ITEM);
                if (!item || RULE.test(lines[i]) || indentOf(lines[i]) > base + 1 || indentOf(lines[i]) < base || /\d/.test(item[2]) !== ordered) break;
                // Everything indented below the marker belongs to this item (nested lists, extra lines, code).
                const inner = [item[3]];
                i++;
                while (i < lines.length) {
                    if (!lines[i].trim()) {
                        const next = lines.slice(i).find((l) => l.trim());
                        if (next === undefined || indentOf(next) <= base) break;
                        inner.push('');
                    } else if (indentOf(lines[i]) > base) inner.push(lines[i]);
                    else if (startsBlock(lines[i])) break;
                    else inner.push(lines[i]); // a wrapped line without indentation
                    i++;
                }
                const pad = Math.min(...inner.slice(1).filter((l) => l.trim()).map(indentOf), 99);
                items.push(blocks([inner[0], ...inner.slice(1).map((l) => l.slice(Math.min(pad, l.length)))]));
                // A blank line between two items does not end the list.
                let j = i;
                while (j < lines.length && !lines[j].trim()) j++;
                const next = lines[j]?.match(ITEM);
                if (j > i && next && indentOf(lines[j]) >= base && indentOf(lines[j]) <= base + 1 && /\d/.test(next[2]) === ordered) {
                    loose = true;
                    i = j;
                }
            }
            out.push({ type: 'list', ordered, start: ordered ? parseInt(first[2], 10) : undefined, loose, items });
            continue;
        }

        const para = [];
        while (i < lines.length && lines[i].trim() && !(para.length && startsBlock(lines[i]))) para.push(lines[i++].trim());
        out.push({ type: 'p', parts: inline(para.join('\n')) });
    }
    return out;
}

// Only the marks, at least as many as opened it: "```sh" inside a longer block does not close it.
const closes = (line, mark) => line.trim().length >= mark.length && line.trim().split('').every((c) => c === mark[0]);
const startsBlock = (line) => FENCE.test(line) || HEADING.test(line) || RULE.test(line) || /^\s*>/.test(line) || ITEM.test(line);

// Code first, so nothing inside backticks is read as bold or a link. `_` needs a word edge: snake_case stays as it is.
const INLINE = /(`+)(.+?)\1(?!`)|\*\*(?=\S)([\s\S]+?)(?<=\S)\*\*(?!\*)|\[([^\]\n]+)\]\(([^)\s]+)\)|(https?:\/\/[^\s<>()`*]+[^\s<>()`*.,;:!?'"”])|(?<![\w*])\*(?=[^\s*])([^*\n]+?)(?<=\S)\*(?![\w*])|(?<![\w_])_(?=[^\s_])([^_\n]+?)(?<=\S)_(?![\w_])/g;

/** Inline parts: strings, or { type: 'code'|'b'|'i'|'a', … }. */
export function inline(text) {
    const out = [];
    let at = 0;
    for (const m of text.matchAll(INLINE)) {
        if (m.index > at) out.push(text.slice(at, m.index));
        at = m.index + m[0].length;
        if (m[1]) out.push({ type: 'code', text: m[2].trim() || m[2] });
        else if (m[3] !== undefined) out.push({ type: 'b', parts: inline(m[3]) });
        else if (m[4] !== undefined) {
            // Only web links are clickable; a link to a file in the project would lead nowhere here.
            if (/^https?:\/\//i.test(m[5])) out.push({ type: 'a', href: m[5], parts: inline(m[4]) });
            else out.push({ type: 'code', text: m[4].replace(/^`|`$/g, '') });
        } else if (m[6]) out.push({ type: 'a', href: m[6], parts: [m[6]] });
        else out.push({ type: 'i', parts: inline(m[7] ?? m[8]) });
    }
    if (at < text.length) out.push(text.slice(at));
    return out;
}
