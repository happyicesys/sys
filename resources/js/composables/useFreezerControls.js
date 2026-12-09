import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useToast } from 'vue-toastification';
import { FreezerStatus } from '@/support/freezerStatus';
import { t, tk } from '@/i18n';

/**
 * Talks to FreezerControlController for one freezer: polls its state, sends one command at a time,
 * and reports the verdict. Kept out of the panel component so the markup is only markup — the panel
 * was 500 lines of layout and transport together, and the polling rules below are the part that is
 * easy to get wrong.
 *
 * Polling: 2 s while a command is outstanding (the answer is what the user is waiting for), 20 s
 * otherwise, and nothing at all while the tab is hidden — a dashboard left open overnight should not
 * wake the machine's 4G link every 20 s.
 *
 * @param {import('vue').Ref<number>|number} vendId
 */
export function useFreezerControls(vendId) {
    const id = () => (typeof vendId === 'object' ? vendId.value : vendId);
    const toast = useToast();

    const loaded = ref(false);
    const sending = ref(false);
    const limit = ref(20);
    const now = ref(Date.now());
    const data = ref({ commands: [], setpoint: { min: -30, max: -5 }, delta: { min: 1, max: 25 }, pending: false, supported: false });

    // Whether the machine is on MQTT now decides whether any part's bulb can be green.
    const status = computed(() => FreezerStatus.from(data.value.status, { machineOnline: !!data.value.is_online }));
    /**
     * Sending anything at all: permission, a new enough app, and no command already outstanding.
     * `canSend` adds "the machine is online" on top, because a command to an offline freezer is
     * accepted here and then expires unanswered a minute later — the buttons say so instead
     * (Brian, 2026-09-16). Sync stays on `canSync`: it changes nothing and is how you find out
     * whether the machine is really gone.
     */
    const canSync = computed(() => data.value.can_control && data.value.supported && !data.value.pending && !sending.value);
    const canSend = computed(() => canSync.value && !!data.value.is_online);

    /** Why the controls are disabled, for the hover — empty when they are not. */
    const blockedReason = computed(() => {
        if (!data.value.can_control) return t('You do not have permission to send commands to this machine.');
        if (!data.value.supported) return t("This machine's app is too old for remote controls.");
        if (data.value.pending || sending.value) return t('Waiting for the machine to answer the last command.');
        if (!data.value.is_online) return t('The machine is offline, so it cannot receive commands. Press Sync now to check.');
        return '';
    });
    /** Older than 10 minutes and the panel stops presenting the snapshot as current. */
    const statusStale = computed(() => !data.value.status_at || now.value - Date.parse(data.value.status_at) > 10 * 60 * 1000);
    const lastSetpoint = computed(() => data.value.setpoint?.last ?? null);

    /**
     * The op we are waiting on, so the row that was pressed can show a spinner instead of the page
     * looking inert for the seconds the freezer takes to answer. Set the moment we POST and kept
     * from the server's own view of the outstanding command afterwards, so a reload (or a second
     * tab) still shows which control is busy.
     */
    const inFlight = ref(null);
    const busyOp = computed(() => {
        if (inFlight.value) return inFlight.value;
        if (!data.value.pending) return null;
        const outstanding = data.value.commands.find((c) => SENT_BY_MARK1.includes(c.source) && c.status === 'pending');
        return outstanding ? outstanding.op : null;
    });

    let timer = null;
    let firstLoad = true;
    const onFirstLoad = [];

    function schedule() {
        clearTimeout(timer);
        now.value = Date.now();
        if (document.hidden) return;
        timer = setTimeout(load, data.value.pending ? 2000 : 20000);
    }

    async function load() {
        try {
            const res = await axios.get(`/vends/${id()}/freezer-controls`, { params: { limit: limit.value } });
            const wasPending = data.value.pending;
            data.value = res.data;
            loaded.value = true;
            if (firstLoad) {
                firstLoad = false;
                onFirstLoad.forEach((fn) => fn(res.data));
            }
            // The command finished while we were polling: say how it went, once. The lock test
            // reports its own steps, so its unlock / lock / status rows raise no toast.
            if (wasPending && !res.data.pending && !lockTest.value.running) {
                const last = res.data.commands.find((c) => c.source === 'mark1');
                if (last && last.op !== 'status') {
                    last.status === 'ok'
                        ? toast.success(t(':command: done', { command: describeCommand(last) }))
                        : isFailedSelfCheck(last)
                            ? toast.warning(selfCheckSummary(last), { timeout: 10000 })
                            : toast.warning(t(':command: :result', { command: describeCommand(last), result: resultLabel(last.status) }));
                }
            }
        } catch (e) {
            loaded.value = true;
        }
        schedule();
    }

    async function send(op, args = {}) {
        if (op === 'status' ? !canSync.value : !canSend.value) return;
        sending.value = true;
        inFlight.value = op;
        try {
            await axios.post(`/vends/${id()}/freezer-controls`, { op, args });
            await load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Could not send the command.'));
        } finally {
            sending.value = false;
            inFlight.value = null;
        }
    }

    /**
     * Test lock (Brian, 2026-11-10): unlock, lock again, then read the lock back. The host itself
     * says whether the latch moved — 开锁成功 / 关锁成功, or refused with 开锁超时(损坏,锁舌卡住) when it
     * is jammed (50001, 2026-10-31) — so the verdict is its answers plus the lock state it reports
     * after. A lock is sent even when the unlock failed: the safe direction, whatever happened.
     */
    const lockTest = ref({ running: false, step: null, steps: [], verdict: null, at: null });
    const LOCK_TEST_PAUSE_MS = 3000;

    /** POST one op and wait for the machine's answer to THAT command (by id), polling every 2 s. */
    async function runAndWait(op) {
        const res = await axios.post(`/vends/${id()}/freezer-controls`, { op, args: {} });
        const commandId = res.data.id;
        const deadline = Date.now() + 100 * 1000; // TTL 60 s + the 30 s the server waits before "timeout"
        while (Date.now() < deadline) {
            await new Promise((r) => setTimeout(r, 2000));
            const poll = await axios.get(`/vends/${id()}/freezer-controls`, { params: { limit: limit.value } });
            data.value = poll.data;
            now.value = Date.now();
            const command = poll.data.commands.find((c) => c.id === commandId);
            if (command && command.status !== 'pending') return command;
        }
        return { op, status: 'timeout', message: null };
    }

    async function runLockTest() {
        if (!canSend.value || !data.value.can_door || lockTest.value.running) return;
        clearTimeout(timer);
        const steps = [];
        lockTest.value = { running: true, step: 'unlock', steps, verdict: null, at: null };
        const record = (op, command) => steps.push({ op, status: command.status, message: command.message || null });
        try {
            const unlock = await runAndWait('unlock');
            record('unlock', unlock);
            if (unlock.status === 'busy') {
                // A customer sale: the machine refuses every door command, so there is nothing to test.
                lockTest.value.verdict = lockTestVerdict(unlock, null, null);
                return;
            }
            if (unlock.status === 'ok') {
                lockTest.value.step = 'pause';
                await new Promise((r) => setTimeout(r, LOCK_TEST_PAUSE_MS));
            }
            lockTest.value.step = 'lock';
            const lock = await runAndWait('lock');
            record('lock', lock);
            lockTest.value.step = 'status';
            const sync = await runAndWait('status');
            record('status', sync);
            const lockState = FreezerStatus.from(data.value.status).door.lockState ?? null;
            lockTest.value.verdict = lockTestVerdict(unlock, lock, lockState);
        } catch (e) {
            lockTest.value.verdict = { result: 'error', lockState: null, text: e.response?.data?.message || t('Could not send the command.') };
        } finally {
            lockTest.value.running = false;
            lockTest.value.step = null;
            lockTest.value.at = Date.now();
            schedule();
        }
    }

    function setLimit(value) {
        limit.value = value;
        load();
    }

    /** Runs once, after the first successful poll — the setpoint stepper opens on the stored value. */
    function whenLoaded(fn) {
        onFirstLoad.push(fn);
    }

    function onVisibility() {
        if (!document.hidden) load();
    }

    onMounted(() => {
        load();
        document.addEventListener('visibilitychange', onVisibility);
    });
    onUnmounted(() => {
        clearTimeout(timer);
        document.removeEventListener('visibilitychange', onVisibility);
    });

    return { data, status, loaded, sending, busyOp, canSend, canSync, blockedReason, statusStale, lastSetpoint, limit, now, load, send, setLimit, whenLoaded, lockTest, runLockTest };
}

/** Sources that are commands mark1 sent (a person, or the setpoint schedule), as opposed to machine reports. */
const SENT_BY_MARK1 = ['mark1', 'schedule'];

const OP_LABELS = {
    status: tk('Sync status'),
    lock: tk('Lock door'),
    unlock: tk('Unlock door'),
    fan: tk('Demist fan'),
    demistfan: tk('Demist fan (auto)'),
    demistmode: tk('Demist fan mode'),
    costume: tk('Event costume'),
    light: tk('Light'),
    compressor: tk('Compressor'),
    comprmode: tk('Compressor control'),
    fanmode: tk('Fan control'),
    setpoint: tk('Setpoint'),
    delta: tk('Delta (C0)'),
    volume: tk('Volume'),
    logs: tk('Pull logs'),
    boot: tk('Machine booted'),
    selfcheck: tk('Self-check'),
    restart: tk('Restart app'),
    reboot: tk('Reboot Android'),
    photo: tk('Take photo'),
    diag: tk('Diagnostics'),
    sdkcall: tk('SDK call'),
    beep: tk('Beep'),
    power: tk('Mains'),
    thermostat: tk('Compressor handed back'),
    camera: tk('Camera'),
};

const RESULT_LABELS = {
    pending: tk('waiting'),
    ok: tk('done'),
    refused: tk('refused'),
    indeterminate: tk('no answer from host'),
    unsupported: tk('not supported'),
    busy: tk('busy (sale)'),
    invalid: tk('invalid'),
    expired: tk('expired'),
    duplicate: tk('duplicate'),
    error: tk('error'),
    timeout: tk('no answer'),
};

/** One row of the timeline in words — shared by the table and the toast. */
export function describeCommand(command) {
    const args = command.args || {};
    if (command.op && command.op.startsWith('error:')) return t('Error logged by :source', { source: command.op.slice(6) });
    if (command.op === 'compressor' && args.on === false && args.minutes) {
        return t('Compressor off for :hours h', { hours: args.minutes === 30 ? '0.5' : args.minutes / 60 });
    }
    if ('on' in args) return args.on ? t(':label on', { label: opLabel(command.op) }) : t(':label off', { label: opLabel(command.op) });
    if ('celsius' in args) return `${opLabel(command.op)} ${args.celsius} °C`;
    if ('step' in args) return `${opLabel(command.op)} ${args.step}`;
    if (command.op === 'logs') {
        return t('Pull logs') + (args.minutes ? ` · ${t('last :minutes min', { minutes: args.minutes })}` : '') + (args.grep ? ` · "${args.grep}"` : '');
    }
    if (command.op === 'photo') return t('Take photo · camera :camera', { camera: args.cameraId ?? 0 });
    if (command.op === 'diag') return `${t('Diagnostics')} · ${args.probe || '?'}`;
    if (command.op === 'sdkcall') return `${t('SDK call')} · ${args.action || '?'}`;
    if (command.op === 'beep') return `${t('Beep')} · ${args.seconds ?? 3} s`;
    return opLabel(command.op);
}

function opLabel(op) {
    return OP_LABELS[op] ? t(OP_LABELS[op]) : op;
}

export function resultLabel(status) {
    return RESULT_LABELS[status] ? t(RESULT_LABELS[status]) : status;
}

/**
 * A self-check the app answers `refused` RAN: one of the machine's own checks failed (e.g. a camera
 * offline). Shown as "n failed" in amber with what failed, never as a refused command.
 */
export function isFailedSelfCheck(command) {
    return command?.op === 'selfcheck' && command.status === 'refused';
}

/** "Self-check: 1 of 7 failed — second camera offline" for the toast. */
export function selfCheckSummary(command) {
    const failed = command.failed_checks || [];
    const counts = command.checks;
    const head = counts
        ? t('Self-check: :failed of :total failed', { failed: counts.failed || failed.length || 1, total: counts.checks })
        : t('Self-check: a check failed');
    return failed.length ? `${head} — ${failed.join(', ')}` : head;
}

/** The result badge's words for one timeline row (a failed self-check reads "n failed"). */
export function commandResultLabel(command) {
    if (isFailedSelfCheck(command)) {
        const n = command.checks?.failed || command.failed_checks?.length || 1;
        return t(':count failed', { count: n });
    }
    return resultLabel(command.status);
}

export function commandResultBadge(command) {
    return isFailedSelfCheck(command) ? 'bg-amber-100 text-amber-800' : resultBadge(command.status);
}

export function resultBadge(status) {
    if (status === 'ok') return 'bg-green-100 text-green-800';
    if (status === 'pending') return 'bg-sky-100 text-sky-800 animate-pulse';
    if (['timeout', 'indeterminate', 'busy'].includes(status)) return 'bg-amber-100 text-amber-800';
    if (status === 'duplicate') return 'bg-gray-100 text-gray-700';
    return 'bg-red-100 text-red-800';
}

/**
 * The lock test's answer, from the host's own replies and the lock state it reports afterwards:
 * - `ok`: it opened, locked again, and reads locked (or does not say).
 * - `stuck_locked`: the latch would not open (the jam the host reports as 开锁超时).
 * - `stuck_open`: it opened and will not lock again, or reads unlocked afterwards. Someone must go.
 * - `busy`: a customer sale was running, so the machine refused; nothing was tested.
 * - `no_answer`: the machine never answered, so nothing is known about the lock.
 * - `unclear`: any other mix (an indeterminate host reply, an app that does not know the op).
 *
 * @returns {{result: string, lockState: string|null}}
 */
export function lockTestVerdict(unlock, lock, lockState) {
    const verdict = (result) => ({ result, lockState });
    const silent = (c) => !c || ['timeout', 'expired', 'pending'].includes(c.status);
    if (unlock?.status === 'busy') return verdict('busy');
    if (lockState === 'unlocked') return verdict('stuck_open');
    if (silent(unlock) && silent(lock)) return verdict('no_answer');
    if (unlock?.status === 'ok' && lock?.status === 'ok') return verdict(lockState === 'locked' || lockState === null ? 'ok' : 'unclear');
    if (unlock?.status === 'ok' && lock?.status === 'refused') return verdict('stuck_open');
    if (unlock?.status === 'refused') return verdict('stuck_locked');
    return verdict('unclear');
}
