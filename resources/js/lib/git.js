// Ghost suggests git, the user runs it. Helpers for showing copyable commands; nothing here runs git.

/** Text typed while a run is active that means "stop", never a new request (matches the backend's 409). */
export const STOP_PATTERN = /^\s*(stop|cancel|abort|halt|kill)\b/i;

/** Quote for a POSIX shell: 'it'\''s'. */
export const shq = (s) => `'${String(s).replace(/'/g, `'\\''`)}'`;

/**
 * Commands for the handoff card from the (edited) suggestions. `paths`: the run's own files, so only
 * those get staged; null (older runs, no snapshot from the start) falls back to `git add -A`.
 * `name`, `email`: who commits (author and committer); empty leaves it to your own git config.
 */
export function handoffCommands({ branch, commit, paths = null, name = '', email = '' }) {
    const [subject, ...rest] = String(commit ?? '').trim().split('\n');
    const body = rest.join('\n').trim();
    const lines = [];
    if (branch?.trim()) lines.push(`git switch -c ${shq(branch.trim())}`);
    const own = paths === null ? null : paths.filter((f) => !f.startsWith('.aiw/'));
    lines.push(own === null ? 'git add -A' : own.length ? `git add -- ${own.map(shq).join(' ')}` : 'git status  # the run changed no files');
    const as = (name.trim() ? ` -c user.name=${shq(name.trim())}` : '') + (email.trim() ? ` -c user.email=${shq(email.trim())}` : '');
    lines.push(`git${as} commit -m ${shq(subject || 'update')}${body ? ` -m ${shq(body)}` : ''}`);
    return lines.join('\n');
}

export async function copyText(text) {
    try {
        await navigator.clipboard.writeText(text);
        return true;
    } catch {
        // Clipboard API needs a secure context; fall back to a hidden textarea.
        const ta = Object.assign(document.createElement('textarea'), { value: text });
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        const ok = document.execCommand('copy');
        ta.remove();
        return ok;
    }
}
