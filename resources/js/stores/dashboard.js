import { acceptHMRUpdate, defineStore } from 'pinia';
import { computed, ref, watch } from 'vue';
import { echo } from '@laravel/echo-vue';
import { api } from '../lib/api';

const STREAM_LIMIT = 400;

export const useDashboardStore = defineStore('dashboard', () => {
    const projects = ref([]);
    const overview = ref(null);
    const projectId = ref(Number(localStorage.getItem('ghost.project')) || null);
    const project = ref(null);
    const agents = ref([]);
    const engineList = ref([]);
    const currentRequest = ref(null);
    const approvals = ref([]);
    const activity = ref([]);
    const stream = ref([]);
    const streamRunId = ref(null);
    const waiting = ref([]); // requests you queued behind the active one
    const phasePresets = ref([]);
    const loading = ref(true);
    const connected = ref(false);
    let channelName = null;

    const runs = computed(() => currentRequest.value?.runs ?? []);
    const streamRun = computed(() => activity.value.find((r) => r.id === streamRunId.value) ?? null);
    const isBusy = computed(() => ['queued', 'running', 'needs_approval', 'paused'].includes(currentRequest.value?.status));
    const paused = computed(() => currentRequest.value?.status === 'paused' || !!currentRequest.value?.pause_requested);

    async function loadMeta() {
        const [a, e] = await Promise.all([api.get('/agents').catch(() => null), api.get('/engines').catch(() => null)]);
        if (a?.length) agents.value = a;
        if (e) engineList.value = e;
    }

    async function loadProjects() {
        const res = await api.raw('/projects').catch(() => ({ data: [], meta: null }));
        projects.value = res.data ?? [];
        overview.value = res.meta;
        if (!projects.value.find((p) => p.id === projectId.value)) projectId.value = projects.value[0]?.id ?? null;
    }

    async function load() {
        if (!projectId.value) {
            project.value = null;
            loading.value = false;
            return;
        }
        loading.value = true;
        try {
            const data = await api.get(`/projects/${projectId.value}/dashboard`);
            project.value = data.project;
            if (data.agents?.length) agents.value = data.agents;
            currentRequest.value = data.current_request;
            waiting.value = data.waiting ?? [];
            if (data.phase_presets) phasePresets.value = data.phase_presets;
            approvals.value = data.approvals;
            activity.value = data.activity;
            stream.value = data.stream;
            streamRunId.value = data.stream[0]?.run_id ?? data.activity[0]?.id ?? null;
            subscribe();
        } finally {
            loading.value = false;
        }
    }

    async function selectProject(id) {
        projectId.value = id;
        localStorage.setItem('ghost.project', String(id));
        await load();
    }

    function subscribe() {
        const name = `projects.${projectId.value}`;
        if (channelName === name) return;
        try {
            if (channelName) echo().leave(channelName);
            channelName = name;
            echo().channel(name).listen('.activity', ({ kind, data }) => apply(kind, data));
            const conn = echo().connector?.pusher?.connection;
            conn?.bind('state_change', ({ current }) => (connected.value = current === 'connected'));
            connected.value = conn?.state === 'connected';
        } catch {
            connected.value = false;
        }
    }

    function upsert(list, item, { prepend = true } = {}) {
        const i = list.findIndex((x) => x.id === item.id);
        if (i >= 0) list.splice(i, 1, { ...list[i], ...item });
        else prepend ? list.unshift(item) : list.push(item);
    }

    // A live update arrived shortened (too big for the websocket): fetch the full state over HTTP.
    let refreshTimer = null;
    function refreshSoon() {
        clearTimeout(refreshTimer);
        refreshTimer = setTimeout(refresh, 400);
    }
    async function refresh() {
        if (!projectId.value) return;
        const data = await api.get(`/projects/${projectId.value}/dashboard`).catch(() => null);
        if (!data) return;
        currentRequest.value = data.current_request;
        approvals.value = data.approvals;
        activity.value = data.activity;
        waiting.value = data.waiting ?? [];
    }

    function apply(kind, data) {
        if (data?._truncated && kind !== 'run.event') refreshSoon();
        switch (kind) {
            case 'run.event':
                if (data.run_id !== streamRunId.value) {
                    if (data.run_id < (streamRunId.value ?? 0)) return;
                    streamRunId.value = data.run_id;
                    stream.value = [];
                }
                stream.value.push(data);
                if (stream.value.length > STREAM_LIMIT) stream.value.splice(0, stream.value.length - STREAM_LIMIT);
                break;

            case 'run.updated':
                upsert(activity.value, data);
                if (currentRequest.value?.id === data.work_request_id) {
                    currentRequest.value.runs ??= [];
                    upsert(currentRequest.value.runs, data, { prepend: false });
                }
                if (data.status === 'running' && data.id > (streamRunId.value ?? 0)) {
                    streamRunId.value = data.id;
                    stream.value = [];
                }
                break;

            case 'request.updated':
                // A request you queued stays out of the way until it starts.
                if (data.status === 'waiting') {
                    if (!waiting.value.some((w) => w.id === data.id)) waiting.value.push({ id: data.id, title: data.title, created_at: data.created_at });
                    break;
                }
                waiting.value = waiting.value.filter((w) => w.id !== data.id);
                if (!currentRequest.value || data.id >= currentRequest.value.id) {
                    const keep = currentRequest.value?.id === data.id ? currentRequest.value : { runs: [], approvals: [] };
                    currentRequest.value = { ...keep, ...data, runs: keep.runs, approvals: keep.approvals };
                }
                break;

            case 'approval.updated':
                if (data.status === 'pending') upsert(approvals.value, data);
                else approvals.value = approvals.value.filter((a) => a.id !== data.id);
                if (currentRequest.value?.id === data.work_request_id) {
                    currentRequest.value.approvals ??= [];
                    upsert(currentRequest.value.approvals, data, { prepend: false });
                }
                break;
        }
    }

    /**
     * phases: step ids you ticked (custom), or phasePreset alone (the backend narrows it to the workflow).
     * queue: explicit "Queue as new request" while another one runs. Typing never starts a run by itself.
     */
    // intent 'new': you chose to send text that reads like "continue" as a new request anyway.
    // Returns the request; `continued` is true when Ghost continued an earlier run instead of creating one.
    async function submitRequest({ body, type = 'auto', engineMode = 'auto', gates = undefined, budget = undefined, agents: agentOverrides = undefined, project: targetProject = null, phases = undefined, phasePreset = undefined, diffBase = undefined, suggestGit = undefined, queue = false, attachments = undefined, intent = undefined }) {
        const pid = targetProject ?? projectId.value;
        if (pid !== projectId.value) await selectProject(pid);
        const res = await api.raw(`/projects/${pid}/requests`, {
            body, type, engine_mode: engineMode, gates, budget_tokens: budget, agents: agentOverrides,
            phases, phase_preset: phasePreset, diff_base: diffBase || undefined, suggest_git: suggestGit, queue: queue || undefined, attachments: attachments?.length ? attachments : undefined, intent,
        }, 'POST');
        const created = res.data ?? res;
        if (res.continued) {
            await load();
            return { ...created, continued: true };
        }
        if (created.status === 'waiting') {
            if (!waiting.value.some((w) => w.id === created.id)) waiting.value.push({ id: created.id, title: created.title, created_at: created.created_at });
        } else {
            currentRequest.value = { ...created, runs: [], approvals: [] };
        }
        // The backend remembered this choice for the project; mirror it so the composer shows it next time.
        if (project.value?.id === pid && (phases || phasePreset)) {
            project.value = { ...project.value, default_phases: { preset: phasePreset ?? 'custom', steps: phases ?? null } };
        }
        return created;
    }

    // extra: the environment gate's answers ({ connection, commit }).
    async function decide(approval, approved, feedback = null, extra = {}) {
        await api.post(`/approvals/${approval.id}/decision`, { approved, feedback, ...extra });
        approvals.value = approvals.value.filter((a) => a.id !== approval.id);
        await load();
    }

    async function control(action, payload = {}) {
        if (!currentRequest.value) return;
        const updated = await api.post(`/requests/${currentRequest.value.id}/${action}`, payload);
        currentRequest.value = { ...currentRequest.value, ...updated, runs: currentRequest.value.runs, approvals: currentRequest.value.approvals };
    }
    const togglePause = () => control(paused.value ? 'resume' : 'pause');

    /** Continue a failed or stopped run where it ended (same step, story and review notes). */
    async function continueRequest(id) {
        const r = await api.post(`/requests/${id}/continue`);
        await load();
        return r;
    }

    // ---- The request box as a conversation, kept per project in this browser ----
    const threads = ref(JSON.parse(localStorage.getItem('ghost.chat') || '{}'));
    const thread = computed(() => threads.value[projectId.value] ?? []);
    function saveThreads() {
        localStorage.setItem('ghost.chat', JSON.stringify(threads.value));
    }
    /** Add a line to the current project's conversation. extra: { choices, asked } for Ghost's questions. */
    function say(from, text, extra = {}, pid = projectId.value) {
        if (!pid || !text) return;
        const list = [...(threads.value[pid] ?? []), { id: `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`, from, text, at: new Date().toISOString(), ...extra }];
        threads.value = { ...threads.value, [pid]: list.slice(-40) };
        saveThreads();
    }
    /** Ghost's question was answered: its choices go away. */
    function settle(messageId) {
        const pid = projectId.value;
        threads.value = { ...threads.value, [pid]: (threads.value[pid] ?? []).map((m) => (m.id === messageId ? { ...m, choices: undefined, settled: true } : m)) };
        saveThreads();
    }
    function clearThread() {
        threads.value = { ...threads.value, [projectId.value]: [] };
        saveThreads();
    }
    /** Ghost reads your message: continue, ask which run, a note to the agent at work, or "new". */
    const chat = (text) => api.post(`/projects/${projectId.value}/chat`, { text });

    // Ghost speaks up when it pauses a run (out of quota, an error) and when a run ends, once each.
    const spoken = new Set(JSON.parse(localStorage.getItem('ghost.chat.spoken') || '[]'));
    function speakOnce(key, text, pid) {
        if (spoken.has(key)) return;
        spoken.add(key);
        localStorage.setItem('ghost.chat.spoken', JSON.stringify([...spoken].slice(-300)));
        say('ghost', text, {}, pid);
    }
    watch(
        () => (currentRequest.value ? [currentRequest.value.id, currentRequest.value.status, currentRequest.value.hold?.at ?? ''].join('|') : ''),
        () => {
            const r = currentRequest.value;
            const pid = projectId.value;
            if (!r || !pid || r.project_id !== pid) return;
            if (r.status === 'paused' && r.hold?.text) speakOnce(`hold:${r.id}:${r.hold.at}`, r.hold.text, pid);
            else if (r.status === 'completed') speakOnce(`done:${r.id}`, `Done: #${r.id} “${r.title}”.`, pid);
            else if (r.status === 'stopped') speakOnce(`stopped:${r.id}`, `Stopped #${r.id} “${r.title}”. Say “continue” if you want it to go on from there.`, pid);
            else if (r.status === 'failed') speakOnce(`failed:${r.id}`, `#${r.id} “${r.title}” ended with an error: ${r.summary ?? 'no details'}. Say “continue” to pick it up where it stopped.`, pid);
        },
        { immediate: true },
    );
    const message = (text) => control('message', { text });

    // Requests in flight in any project (the sidebar's "Running now"); realtime only covers the open project.
    const running = ref([]);
    async function loadRunning() {
        const res = await api.raw('/requests?status=active').catch(() => null);
        if (res) running.value = res.data ?? [];
    }
    async function stopRequest(id) {
        const updated = await api.post(`/requests/${id}/stop`);
        if (currentRequest.value?.id === id) {
            currentRequest.value = { ...currentRequest.value, ...updated, runs: currentRequest.value.runs, approvals: currentRequest.value.approvals };
        }
        await Promise.all([loadRunning(), loadProjects()]);
    }
    async function stopAll() {
        await Promise.allSettled(running.value.map((r) => api.post(`/requests/${r.id}/stop`)));
        await Promise.all([loadRunning(), loadProjects(), projectId.value ? load() : null]);
    }
    async function startWaiting(id) {
        await api.post(`/requests/${id}/start`);
        waiting.value = waiting.value.filter((w) => w.id !== id);
        await Promise.all([load(), loadRunning()]);
    }
    async function dropWaiting(id) {
        await api.post(`/requests/${id}/stop`);
        waiting.value = waiting.value.filter((w) => w.id !== id);
    }

    // Read-only git facts. Ghost never runs a git write; these only feed panels and copyable commands.
    const projectGit = (pid = projectId.value) => api.get(`/projects/${pid}/git`);
    const requestGit = (id) => api.get(`/requests/${id}/git`);
    async function updateProject(id, patch) {
        const updated = await api.patch(`/projects/${id}`, patch);
        const i = projects.value.findIndex((p) => p.id === id);
        if (i >= 0) projects.value.splice(i, 1, { ...projects.value[i], ...updated });
        if (project.value?.id === id) project.value = { ...project.value, ...updated };
        return updated;
    }

    // Ghost forgets the project (its runs and history); the folder and its .aiw/ files stay on disk.
    async function removeProject(id) {
        const res = await api.delete(`/projects/${id}`);
        const wasCurrent = projectId.value === id;
        await loadProjects(); // moves the current project to another one when it was this one
        if (wasCurrent) {
            if (projectId.value) await selectProject(projectId.value);
            else {
                localStorage.removeItem('ghost.project');
                await load();
            }
        }
        return res;
    }

    const scan = (path) => api.post('/projects/scan', { path });
    const browse = (path = '') => api.get(`/projects/browse${path ? `?path=${encodeURIComponent(path)}` : ''}`);
    const makeFolder = (parent, name) => api.post('/projects/folders', { parent, name });

    // Saved run options: each call answers with the full list, which replaces ours.
    async function savePhasePreset(label, steps) {
        phasePresets.value = await api.post('/phase-presets', { label, steps });
        return phasePresets.value.find((p) => p.saved && p.label === label)?.key ?? null;
    }
    async function renamePhasePreset(id, label) {
        phasePresets.value = await api.patch(`/phase-presets/${id}`, { label });
    }
    async function updatePhasePresetSteps(id, steps) {
        phasePresets.value = await api.patch(`/phase-presets/${id}`, { steps });
    }
    async function deletePhasePreset(id) {
        phasePresets.value = await api.delete(`/phase-presets/${id}`);
    }

    // Skills of one project (.aiw/skills/): Tuning edits them, Tuning and Agents assign them to agents.
    const skills = ref([]);
    const skillsProject = ref(null);
    async function loadSkills(pid = projectId.value) {
        if (!pid) return (skills.value = []);
        const list = await api.get(`/projects/${pid}/skills`);
        skillsProject.value = pid;
        skills.value = list;
        return list;
    }
    function putSkill(saved) {
        const i = skills.value.findIndex((x) => x.slug === saved.slug);
        if (i >= 0) skills.value.splice(i, 1, saved);
        else skills.value = [...skills.value, saved].sort((a, b) => a.name.localeCompare(b.name));
        return saved;
    }
    const saveSkill = async (pid, data, slug = null) => putSkill(await (slug ? api.put(`/projects/${pid}/skills/${slug}`, data) : api.post(`/projects/${pid}/skills`, data)));
    const assignSkill = async (pid, slug, agent, assigned) => putSkill(await api.post(`/projects/${pid}/skills/${slug}/assign`, { agent, assigned }));
    async function deleteSkill(pid, slug) {
        await api.delete(`/projects/${pid}/skills/${slug}`);
        skills.value = skills.value.filter((x) => x.slug !== slug);
    }

    async function onboard(path, name = null, engine = 'claude', trust = false, gitInit = false, index = true) {
        const created = await api.post('/projects', { path, name, default_engine: engine, trust, git_init: gitInit, index });
        await loadProjects();
        await selectProject(created.id);
        return created;
    }

    return {
        projects, overview, projectId, project, agents, engineList, currentRequest, approvals, activity, stream, streamRunId, loading, connected,
        runs, streamRun, isBusy, paused, running, loadRunning, stopRequest, stopAll, waiting, startWaiting, dropWaiting, phasePresets,
        projectGit, requestGit, updateProject, removeProject, message,
        loadMeta, loadProjects, load, selectProject, submitRequest, decide, control, togglePause, continueRequest, thread, say, settle, clearThread, chat, scan, browse, makeFolder, savePhasePreset, renamePhasePreset, updatePhasePresetSteps, deletePhasePreset, onboard, apply,
        skills, skillsProject, loadSkills, saveSkill, assignSkill, deleteSkill,
    };
});

// Dev only: pick up new store functions on hot reload instead of keeping the old store until a page refresh.
if (import.meta.hot) import.meta.hot.accept(acceptHMRUpdate(useDashboardStore, import.meta.hot));
