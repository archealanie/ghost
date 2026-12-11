// Agent layout and naming shared by every screen. Keys match the backend's agents.key.
export const PHASES = [
    { name: 'PLAN', keys: ['pm', 'ba', 'architect'], top: 30, color: '#8B95FF' },
    { name: 'BUILD', keys: ['backend', 'frontend', 'devops'], top: 136, color: '#38BDF8' },
    { name: 'VERIFY', keys: ['reviewer', 'qa', 'security'], top: 242, color: '#C084FC' },
    { name: 'SHIP', keys: ['writer'], top: 348, color: '#F472B6' },
];

export const DEFAULT_AGENTS = [
    ['pm', 'Product Manager'], ['ba', 'Business Analyst'], ['architect', 'Architect'],
    ['backend', 'Backend Dev'], ['frontend', 'Frontend Dev'], ['devops', 'DevOps'],
    ['reviewer', 'Code Reviewer'], ['qa', 'QA Engineer'], ['security', 'Security'], ['writer', 'Tech Writer'],
].map(([key, name]) => ({ key, name }));

export const phaseOf = (key) => PHASES.find((p) => p.keys.includes(key));
export const phaseColor = (key) => phaseOf(key)?.color ?? '#8B95FF';

export const ENGINE_LABELS = { claude: 'Claude', codex: 'Codex', gemini: 'Gemini', openai: 'OpenAI' };

export const STEP_TASKS = {
    plan: 'Write the plan',
    prd: 'Write the PRD and stories',
    brief: 'Write the brief and stories',
    spec: 'Write the tech spec',
    architecture: 'Design the architecture',
    scaffold: 'Scaffold the project',
    reproduce: 'Reproduce the bug',
    implement: 'Implement the story',
    review: 'Review the diff',
    test: 'Run the tests',
    verify: 'Verify the fix',
    security: 'Security checks',
    docs: 'Write the docs',
    index: 'Index the codebase',
};

export const STEP_LABELS = {
    plan: 'Plan', prd: 'PRD', brief: 'Brief', spec: 'Spec', architecture: 'Architecture', scaffold: 'Scaffold', reproduce: 'Reproduce',
    implement: 'Implement', review: 'Review', test: 'Test', verify: 'Verify', security: 'Security', docs: 'Docs', index: 'Index',
};

export const AGENT_NAMES = Object.fromEntries(DEFAULT_AGENTS.map((a) => [a.key, a.name]));
AGENT_NAMES.developer = 'Backend / Frontend Dev';

export const TYPES = {
    new_project: { name: 'New project', desc: 'Scaffold from an idea. PRD to deployable repo.' },
    feature: { name: 'Feature', desc: 'Add a capability to an existing codebase.' },
    adjustment: { name: 'Adjustment', desc: 'Small change to behaviour, copy or UI.' },
    bugfix: { name: 'Bugfix', desc: 'Reproduce, fix, verify. Failing test first.' },
};

export const TIER_LABELS = { deep: 'Deep', standard: 'Standard', fast: 'Fast' };

/** Model name for an engine at a tier, from /api/engines. */
export function modelFor(engines, engine, tier) {
    const e = engines.find((x) => x.key === engine);
    const t = e?.tiers?.[tier];
    if (!t) return tier;
    return t.model ?? (t.effort ? `${t.effort} effort` : 'default');
}

/** Status words → colour token, as in the mockup. */
export function tone(status) {
    if (status === 'working' || status === 'advising') return 'var(--green)';
    if (status === 'needs you' || status?.startsWith('waiting')) return 'var(--amber)';
    if (status === 'failed') return 'var(--red)';
    if (status === 'done') return 'var(--blue)';
    return 'var(--muted)';
}

export function pill(status) {
    return (
        { working: 'ACTIVE', advising: 'ADVISING', 'needs you': 'NEEDS YOU', idle: 'IDLE', done: 'DONE', failed: 'FAILED' }[status] ??
        (status?.startsWith('waiting') ? 'WAITING' : 'HANDOFF')
    );
}

export const KIND_COLORS = { task: 'var(--accent)', consult: 'var(--blue)', gate: 'var(--amber)', done: 'var(--green)', issue: 'var(--red)' };
