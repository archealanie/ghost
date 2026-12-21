// Agent layout and naming shared by every screen. Keys match the backend's agents.key.
export const PHASES = [
    { name: 'PLAN', keys: ['pm', 'ba', 'architect'], top: 30, color: '#3B9EFF' },
    { name: 'BUILD', keys: ['backend', 'frontend', 'devops'], top: 136, color: '#22D3EE' },
    { name: 'VERIFY', keys: ['reviewer', 'qa', 'security'], top: 242, color: '#60A5FA' },
    { name: 'SHIP', keys: ['writer'], top: 348, color: '#93C5FD' },
];

export const DEFAULT_AGENTS = [
    ['pm', 'Product Manager'], ['ba', 'Business Analyst'], ['architect', 'Architect'],
    ['backend', 'Backend Dev'], ['frontend', 'Frontend Dev'], ['devops', 'DevOps'],
    ['reviewer', 'Code Reviewer'], ['qa', 'QA Engineer'], ['security', 'Security'], ['writer', 'Tech Writer'],
].map(([key, name]) => ({ key, name }));

export const phaseOf = (key) => PHASES.find((p) => p.keys.includes(key));
export const phaseColor = (key) => phaseOf(key)?.color ?? '#3B9EFF';

export const ENGINE_LABELS = { claude: 'Claude', codex: 'Codex', gemini: 'Gemini', openai: 'OpenAI' };

export const STEP_TASKS = {
    answer: 'Answer your question',
    plan: 'Write the plan',
    prd: 'Write the PRD and stories',
    brief: 'Write the brief and stories',
    spec: 'Write the tech spec',
    architecture: 'Design the architecture',
    scaffold: 'Scaffold the project',
    setup: 'Set up the local environment',
    reproduce: 'Reproduce the bug',
    implement: 'Implement the story',
    review: 'Review the diff',
    test: 'Run the tests',
    verify: 'Verify the fix',
    security: 'Security checks',
    docs: 'Write the docs',
    index: 'Index the codebase',
    handoff: 'Suggest git text',
};

/** Which agent works each workflow step (developer = backend or frontend). */
export const STEP_AGENTS = {
    plan: ['pm'], spec: ['pm'], prd: ['ba'], brief: ['ba'], architecture: ['architect'], scaffold: ['devops'], setup: ['devops'],
    implement: ['backend', 'frontend'], reproduce: ['qa'], review: ['reviewer'], test: ['qa'], verify: ['qa'],
    security: ['security'], docs: ['writer'], index: ['architect'],
};

export const STEP_LABELS = {
    plan: 'Plan', prd: 'PRD', brief: 'Brief', spec: 'Spec', architecture: 'Architecture', scaffold: 'Scaffold', setup: 'Local setup', reproduce: 'Reproduce',
    implement: 'Implement', diagnose: 'Diagnose', refine: 'Requirement fix', review: 'Review', test: 'Test', verify: 'Verify', security: 'Security', docs: 'Docs', index: 'Index',
    handoff: 'Git suggestions',
    answer: 'Answer',
};

export const AGENT_NAMES = Object.fromEntries(DEFAULT_AGENTS.map((a) => [a.key, a.name]));
AGENT_NAMES.developer = 'Backend / Frontend Dev';

export const TYPES = {
    new_project: { name: 'New project', desc: 'Scaffold from an idea. PRD to deployable repo.' },
    feature: { name: 'Feature', desc: 'Add a capability to an existing codebase.' },
    adjustment: { name: 'Adjustment', desc: 'Small change to behaviour, copy or UI.' },
    bugfix: { name: 'Bugfix', desc: 'Reproduce, fix, verify. Failing test first.' },
    question: { name: 'Question', desc: 'One read-only answer. No code changes, no checks.' },
    setup: { name: 'Local environment', desc: 'DevOps starts the project: Docker, dependencies, migrations, seed data. Ends with a report.' },
};

export const TIER_LABELS = { deep: 'Deep', standard: 'Standard', fast: 'Fast' };

/** Model name for an engine at a tier, from /api/engines. */
export function modelFor(engines, engine, tier) {
    const e = engines.find((x) => x.key === engine);
    const t = e?.tiers?.[tier];
    if (!t) return tier;
    return t.model ?? (t.effort ? `${t.effort} effort` : 'default');
}

/**
 * What an agent runs on, from the /api/engines list: the CLI or API and how Ghost calls it,
 * its version, sign-in, and the model configured for the tier.
 */
export function runtimeFor(engines, engineKey, tier) {
    const e = engines.find((x) => x.key === engineKey);
    if (!e) return { product: ENGINE_LABELS[engineKey] ?? engineKey, runs: null, version: null, access: null, accessColor: 'var(--muted)', model: tier, effort: null };
    const t = e.tiers?.[tier];
    const login = e.login;
    const [access, accessColor] = !e.enabled
        ? [e.auth === 'API key' ? 'API key not set' : 'off', 'var(--muted)']
        : login
          ? login.logged_in ? ['signed in', 'var(--green)'] : ['signed out', 'var(--amber)']
          : e.auth === 'API key' ? ['API key set', 'var(--green)'] : ['sign-in not checked', 'var(--muted)'];
    return {
        product: e.product ?? e.label,
        runs: e.runs,
        version: e.health?.ok ? (e.health.version?.match(/\d+\.\d+(\.\d+)?/)?.[0] ?? null) : null,
        access,
        accessColor,
        model: t === null ? 'no model at this tier' : (t?.model ?? 'CLI default model'),
        effort: t?.effort ?? null,
    };
}

/** Status words → colour token, as in the mockup. */
export function tone(status) {
    if (status === 'working' || status === 'advising') return 'var(--green)';
    if (status === 'needs you' || status?.startsWith('waiting')) return 'var(--amber)';
    if (status === 'failed') return 'var(--red)';
    if (status === 'done') return 'var(--info)';
    return 'var(--muted)';
}

export function pill(status) {
    return (
        { working: 'ACTIVE', advising: 'ADVISING', 'needs you': 'NEEDS YOU', idle: 'IDLE', done: 'DONE', failed: 'FAILED', skipped: 'SKIPPED' }[status] ??
        (status?.startsWith('waiting') ? 'WAITING' : 'HANDOFF')
    );
}

export const KIND_COLORS = { task: 'var(--accent)', consult: 'var(--info)', gate: 'var(--amber)', done: 'var(--green)', issue: 'var(--red)' };
