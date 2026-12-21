// A tool call arrives as JSON, cut at 300 characters, so it can not always be parsed: the fields are read one by one.
function field(input, key) {
    const m = input.match(new RegExp(`"${key}":"((?:[^"\\\\]|\\\\.)*)("?)`));
    if (!m) return null;
    let text = m[1];
    try {
        text = JSON.parse(`"${text}"`);
    } catch {
        // cut in the middle of an escape: show it as it came
    }
    return m[2] ? text : text.replace(/(\.\.\.)?$/, '…');
}

/** What a tool call is about, in one line: the file, the search and where, the query or the command. */
export function toolTarget(input, projectPath = '') {
    if (typeof input !== 'string' || !input.startsWith('{')) return input;
    const short = (p) => (projectPath && p?.startsWith(`${projectPath}/`) ? p.slice(projectPath.length + 1) : p === projectPath ? '.' : p);
    const path = short(field(input, 'file_path') ?? field(input, 'notebook_path') ?? field(input, 'path'));
    const pattern = field(input, 'pattern');
    if (pattern) return path ? `${pattern}  in ${path}` : pattern;
    return path ?? field(input, 'query') ?? field(input, 'url') ?? field(input, 'command') ?? field(input, 'description') ?? input;
}
