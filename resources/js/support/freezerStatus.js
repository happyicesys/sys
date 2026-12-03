/**
 * The smart freezer's status snapshot, as an object with opinions.
 *
 * The panel used to read the raw JSON inline (`s?.door?.lockState ?? '—'`, `t.compressorRemoteMode
 * === true ? 'warn' : 'neutral'`), which put the meaning of every field in the template and let the
 * status grid and the control rows drift apart. Both now ask this class, so "what is the fan doing"
 * and "what colour is that" have one answer each.
 *
 * Shape of the payload: FreezerControlController::show -> `status`, written by the APK's
 * FREEZERCTLACK. Every field is optional — an old build, a host that never bound, or a controller
 * off the bus all send less — so every getter degrades to "unknown" instead of throwing.
 */
import { t, tc, tk } from '@/i18n';

/** Chip / tile colours. Grey means "not known", never "off" — see StateChip. */
export const TONE = {
    OK: 'ok',
    ON: 'on',
    OFF: 'off',
    INFO: 'info',
    WARN: 'warn',
    BAD: 'bad',
    UNKNOWN: 'unknown',
};

/**
 * Is a part of the freezer talking to the app right now: the bulb on a status tile (Brian, 2026-11-10).
 * Grey means "cannot tell", never "offline": a part read through the Zijia host is unknown while the
 * host itself is down, and every part is unknown while the machine is off MQTT.
 */
export const LINK = {
    UP: 'up',
    DOWN: 'down',
    UNKNOWN: 'unknown',
};

/** on / off / — for a tri-state flag. */
export function onOff(value) {
    return value === true ? t('on') : value === false ? t('off') : '—';
}

/** Green when on, slate when off, grey when the machine never said. */
export function boolTone(value) {
    return value === true ? TONE.ON : value === false ? TONE.OFF : TONE.UNKNOWN;
}

/**
 * Who is driving the compressor or the fan. "remote (us)" is amber on purpose: it is a state
 * someone has to hand back, or the controller never cycles the cabinet again.
 */
export function modeText(remote) {
    return remote === true ? t('remote (us)') : remote === false ? t('controller') : '—';
}

export function modeTone(remote) {
    return remote === true ? TONE.WARN : remote === false ? TONE.INFO : TONE.UNKNOWN;
}

/** Seconds as the machine's own cadence reads: "60 s" -> "1 min". */
export function everySeconds(seconds) {
    if (!seconds) return '—';
    return seconds % 60 === 0 ? `${seconds / 60} min` : `${seconds} s`;
}

/** The chamber reading and, when there isn't one, the reason in a technician's words. */
class ChamberReading {
    constructor(thermostat) {
        this.t = thermostat || {};
    }

    get celsius() {
        const value = Number(this.t.celsius);
        return this.t.available && Number.isFinite(value) ? value : null;
    }

    get trustworthy() {
        return this.celsius !== null && this.t.connected && this.t.communicating && this.t.sensorOk;
    }

    get text() {
        return this.celsius === null ? '—' : `${this.celsius.toFixed(1)} °C`;
    }

    /** What the number means, or why there is none. */
    get detail() {
        if (!this.t.available) return t('Thermostat not reported by the host plugin');
        if (!this.t.connected) return t('Thermostat port closed');
        if (!this.t.communicating) return t('Thermostat not answering');
        if (!this.t.sensorOk) return t('Probe fault');
        return t(':model · probe OK', { model: this.t.model || t('Thermostat') });
    }

    /**
     * Ice cream holds at −18 °C or colder, so the hero tile is green there, amber on the way up and
     * red once the stock is at risk. An untrustworthy reading is never coloured as if it were fine.
     */
    get tone() {
        if (!this.trustworthy) return TONE.UNKNOWN;
        if (this.celsius <= -18) return TONE.OK;
        if (this.celsius <= -12) return TONE.WARN;
        return TONE.BAD;
    }
}

/**
 * A camera is healthy when the host calls it online (state 在线 or online). `open` only says a
 * stream is running, and the host opens them for a sale — idle cameras are online and not open
 * (50001 on 2026-09-17: three cameras 在线, all open:false), so `open` must not read as a fault.
 */
export function cameraOnline(camera) {
    const state = String(camera?.state ?? '').trim().toLowerCase();
    return state === '在线' || state === 'online' || state === 'connected' || (state === '' && camera?.online === true);
}

/**
 * Friendly names for the cabinet's cameras, by their position in the machine's own list.
 *
 * The host reports ids (3, 4, 5 on the BKX10) and its own labels (主摄 / 辅摄 / 5号摄像头), which say
 * nothing about what a camera sees. On both units we have, list order matches the board's MIPI
 * connectors 0, 1, 2 (confirmed from the self-check lines on 2009 and 50001, 2026-09-18), and Brian
 * named those views: MIPI 0 real-front, MIPI 1 top (down over the baskets), MIPI 2 customer
 * (renamed from Inner / Planar on 2026-11-10, Brian). A machine that ever lists more cameras
 * falls back to its own label.
 */
export const CAMERA_VIEW_NAMES = [tk('Real-Front View'), tk('Top View'), tk('Customer View')];

/** @returns {string} e.g. "Top View (cam 4)". */
export function cameraLabel(camera, index) {
    const view = CAMERA_VIEW_NAMES[index];
    const id = camera?.id ?? '?';
    if (!view) return t('Camera :id', { id }) + (camera?.description ? ' · ' + camera.description : '');
    return t(':view (cam :id)', { view: t(view), id });
}

export class FreezerStatus {
    /**
     * @param {object|null} raw the machine's last snapshot
     * @param {{machineOnline?: boolean}} options whether the machine is on MQTT now (vends.is_online)
     */
    static from(raw, options = {}) {
        return new FreezerStatus(raw, options);
    }

    constructor(raw, { machineOnline = true } = {}) {
        this.raw = raw || null;
        this.machineOnline = machineOnline;
    }

    /**
     * A part's link as the bulb shows it. While the machine is off MQTT nothing it last said is
     * known to be true now, so every part's bulb goes grey rather than keep a green it cannot vouch for.
     */
    link(state) {
        return this.machineOnline ? state : LINK.UNKNOWN;
    }

    /** The app's link to the Zijia host, which every part below is read through. */
    get hostLink() {
        const bridge = this.raw?.bridge;
        if (!bridge) return LINK.UNKNOWN;
        return bridge.bound && bridge.hostReady ? LINK.UP : LINK.DOWN;
    }

    /** A part read through the host: unknown (not offline) while the host itself is down. */
    throughHost(state) {
        return this.hostLink === LINK.UP ? state : LINK.UNKNOWN;
    }

    /** The temperature controller (AG-325) on its serial port. */
    get thermostatLink() {
        const th = this.thermostat;
        if (!th.available) return this.throughHost(LINK.DOWN);
        return th.connected && th.communicating ? LINK.UP : LINK.DOWN;
    }

    /** The lock board, as the host reports it: online / offline. */
    get lockLink() {
        const state = String(this.door.lockOnlineState ?? '').trim().toLowerCase();
        if (state === 'online' || state === '在线') return LINK.UP;
        if (state === 'offline' || state === '离线') return LINK.DOWN;
        return LINK.UNKNOWN;
    }

    /** One camera: online, or listed by the host and not online. */
    cameraLink(camera) {
        return cameraOnline(camera) ? LINK.UP : LINK.DOWN;
    }

    get known() {
        return this.raw !== null;
    }

    get thermostat() {
        return this.raw?.thermostat || { available: false };
    }

    get chamber() {
        return new ChamberReading(this.thermostat);
    }

    get compressorOn() {
        return this.thermostat.compressorOn ?? null;
    }

    get compressorRemote() {
        return this.thermostat.compressorRemoteMode ?? null;
    }

    /** When a timed compressor Off ends (app 40+), epoch ms; null when none is running. */
    get compressorOffUntil() {
        const until = numberOrNull(this.raw?.compressorOffUntil);
        return until !== null && until > 0 ? until : null;
    }

    /** App 40+ takes the compressor to remote itself for a timed Off, so Off works in either mode. */
    get timedOffManaged() {
        return Number(this.raw?.apk?.versionCode ?? 0) >= 40;
    }

    /** The thermostat's fan output (the lid demister); the driver board's reading when the thermostat has none. */
    get fanOn() {
        return this.thermostat.fanOn ?? this.raw?.fanOn ?? null;
    }

    /** App 22+ runs the fan as the lid demister and keeps it on itself. */
    get demistManaged() {
        return Number(this.raw?.apk?.versionCode ?? 0) >= 22;
    }

    get fanRemote() {
        return this.thermostat.fanRemoteMode ?? null;
    }

    /** The controller's own setpoint SP, read back (app 22 + a BoxSDK 1.2.0 plugin); null when not reported. */
    get setPoint() {
        return numberOrNull(this.thermostat.setPoint);
    }

    /** The differential C0: the compressor restarts at setPoint + delta. Same source. */
    get delta() {
        return numberOrNull(this.thermostat.delta);
    }

    /** The host reports the words "true" / "false"; null on a unit whose host cannot read the lamp. */
    get lightState() {
        const state = this.raw?.lightState;
        if (state === 'true' || state === true) return t('on');
        if (state === 'false' || state === false) return t('off');
        return state || null;
    }

    /** How the app runs the demist fan: `always` or `cycle5` (app 36+); null before that. */
    get fanMode() {
        return this.raw?.fanMode ?? null;
    }

    /**
     * The welcome bear's event costume (app 59+): `on` true/false, null before 59. `name` is the costume
     * that app build carries ("christmas"), null when it carries none.
     */
    get eventCostume() {
        const costume = this.raw?.eventCostume;
        return {
            on: typeof costume?.on === 'boolean' ? costume.on : null,
            name: typeof costume?.name === 'string' && costume.name !== '' ? costume.name : null,
        };
    }

    /**
     * Whether Zijia's AI decides this freezer's door sessions (app 64+): true / false, null before 64 (= Zijia, as
     * always). False = our own HappyIce AI decides, Zijia only as the backup (OwnAiJudge).
     */
    get providerAi() {
        return typeof this.raw?.providerAi === 'boolean' ? this.raw.providerAi : null;
    }

    /** The app stops the demist fan in either mode while the lock is unlocked or the lid is open. */
    get fanStoppedByDoor() {
        return this.door.lockState === 'unlocked' || this.door.doorState === 'opened';
    }

    get volume() {
        return this.raw?.volume ?? null;
    }

    get door() {
        return this.raw?.door || {};
    }

    /** "locked · closed" for the door control row. */
    get doorText() {
        return `${this.door.lockState ?? '—'} · ${this.door.doorState ?? '—'}`;
    }

    get doorTone() {
        if (!this.door.lockState) return TONE.UNKNOWN;
        return this.door.lockState === 'unlocked' || this.door.doorState === 'opened' ? TONE.WARN : TONE.OK;
    }

    /** The alarm in English — alarmTone compares it; alarmText is what the page shows. */
    get alarmKey() {
        if (!this.thermostat.available) return '—';
        if (this.thermostat.highTempAlarm) return tk('HIGH temp');
        if (this.thermostat.lowTempAlarm) return tk('LOW temp');
        return tk('none');
    }

    get alarmText() {
        return this.alarmKey === '—' ? '—' : t(this.alarmKey);
    }

    get alarmTone() {
        if (this.alarmKey === 'none') return TONE.OK;
        return this.alarmKey === '—' ? TONE.UNKNOWN : TONE.BAD;
    }

    get telemetry() {
        return this.raw?.telemetry || null;
    }

    /** APK v14: who the machine is to Zijia, and the host/plugin versions that move under us. */
    get identity() {
        return this.raw?.identity || null;
    }

    /** 'present' | 'cut' | null — the box's mains feed as the driver board reports it. */
    get mains() {
        return this.raw?.power?.mains ?? null;
    }

    get humidity() {
        const v = Number(this.raw?.humidity);
        return Number.isFinite(v) ? v : null;
    }

    get watchdog() {
        return this.raw?.watchdog ?? null;
    }

    /** [{id, state, open, description}] as the host lists them; empty when not reported. */
    get cameras() {
        return Array.isArray(this.raw?.cameras) ? this.raw.cameras : [];
    }

    /** Relay duty and cycles from the machine's own thermostat samples (CompressorDutyMeter). */
    get compressorDuty() {
        return this.raw?.compressor || null;
    }

    /** Radar footfall, only once the machine has seen its radar fire (RadarCounter). */
    get radar() {
        return this.raw?.radar || null;
    }

    /**
     * A climbing duty is the earliest sign of a cabinet losing cold. Amber past 80 %, red at 95 %
     * once at least an hour of samples backs the number.
     */
    get dutyTone() {
        const d = this.compressorDuty;
        if (!d || (d.coveredMinutes ?? 0) < 60) return TONE.UNKNOWN;
        if (d.dutyPercent1h >= 95) return TONE.BAD;
        if (d.dutyPercent1h >= 80) return TONE.WARN;
        return TONE.OK;
    }

    /**
     * A command sent while the controller owns the compressor or the fan is accepted by the host and
     * changes nothing, so the panel says so before the button is pressed rather than after.
     */
    get ignoredControls() {
        const notes = [];
        if (this.compressorRemote === false) {
            notes.push(this.timedOffManaged
                ? t('The temperature controller is running the compressor itself, so Compressor On is ignored until you press Remote. Off works either way: the machine takes the compressor to remote for the time you choose.')
                : t('The temperature controller is running the compressor itself, so Compressor on/off is ignored until you press Remote.'));
        }
        if (this.fanRemote === false && !this.demistManaged) {
            notes.push(t('The fan follows the door switch on the controller, so Cabinet fan on/off is ignored until you press Remote under Fan control (app v20+).'));
        }
        return notes;
    }

    /** The secondary status grid, in reading order. The hero chamber tile is rendered separately. */
    get tiles() {
        const bridge = this.raw?.bridge;
        const apk = this.raw?.apk;

        return [
            { label: t('Compressor'), value: onOff(this.compressorOn), tone: boolTone(this.compressorOn) },
            { label: t('Compressor control'), value: modeText(this.compressorRemote), tone: modeTone(this.compressorRemote) },
            { label: t('Cooling demand'), value: onOff(this.thermostat.coolingDemand), tone: boolTone(this.thermostat.coolingDemand) },
            { label: t('Defrost'), value: onOff(this.thermostat.defrosting), tone: this.thermostat.defrosting ? TONE.WARN : boolTone(this.thermostat.defrosting) },
            { label: t('Alarm'), value: this.alarmText, tone: this.alarmTone },
            { label: t('Lock'), value: this.door.lockState ?? '—', tone: this.door.lockState === 'locked' ? TONE.OK : this.door.lockState === 'unlocked' ? TONE.WARN : TONE.UNKNOWN },
            { label: t('Door'), value: this.door.doorState ?? '—', tone: this.door.doorState === 'closed' ? TONE.OK : this.door.doorState === 'opened' ? TONE.WARN : TONE.UNKNOWN },
            { label: t('Lock link'), value: this.door.lockOnlineState ?? '—', tone: this.door.lockOnlineState === 'online' ? TONE.OK : this.lockLink === LINK.DOWN ? TONE.BAD : TONE.UNKNOWN, link: this.link(this.lockLink) },
            this.demistManaged
                ? { label: t('Demist fan'), value: onOff(this.fanOn), tone: this.fanOn === false ? TONE.WARN : boolTone(this.fanOn) }
                : { label: t('Cabinet fan'), value: onOff(this.fanOn), tone: boolTone(this.fanOn) },
            ...(this.demistManaged ? [] : [{ label: t('Fan control'), value: modeText(this.fanRemote), tone: modeTone(this.fanRemote) }]),
            { label: t('Light'), value: this.lightState || t('not reported'), tone: this.lightState ? TONE.INFO : TONE.UNKNOWN },
            { label: t('Volume'), value: this.volume ?? '—', tone: this.volume === 0 ? TONE.WARN : this.volume === null ? TONE.UNKNOWN : TONE.INFO },
            {
                label: t('Host bridge'),
                value: bridge ? (bridge.bound ? (bridge.hostReady ? t('ready') : t('bound, not ready')) : t('not bound')) : '—',
                tone: bridge?.hostReady ? TONE.OK : bridge ? TONE.BAD : TONE.UNKNOWN,
                link: this.link(this.hostLink),
            },
            { label: t('Sale in progress'), value: this.raw?.saleInProgress ? t('yes') : t('no'), tone: this.raw?.saleInProgress ? TONE.WARN : TONE.OFF },
            // The bulb here is the machine itself (the app on MQTT), not the build.
            { label: t('App'), value: apk ? `v${apk.versionName} (${apk.versionCode})` : '—', tone: apk ? TONE.INFO : TONE.UNKNOWN, link: this.machineOnline ? LINK.UP : LINK.DOWN },
            ...this.batch2Tiles,
        ];
    }

    /**
     * One tile per camera, named by what it sees, instead of "2/3 online" that never said which one
     * was down (Brian, 2026-11-10). No list at all (host down, or an app before v14) keeps a single
     * "Cameras" tile with a grey bulb.
     */
    get cameraTiles() {
        const cams = this.cameras;
        if (!cams.length) return [{ label: t('Cameras'), value: '—', tone: TONE.UNKNOWN, link: LINK.UNKNOWN }];
        return cams.map((camera, i) => {
            const up = cameraOnline(camera);
            return {
                label: cameraLabel(camera, i),
                value: (up ? t('online') : t('offline')) + (camera.open === true ? ' · ' + t('streaming') : ''),
                tone: up ? TONE.OK : TONE.BAD,
                link: this.link(this.throughHost(this.cameraLink(camera))),
            };
        });
    }

    /** Tiles that only a v14+ app fills; omitted entirely on older builds so the grid does not show a row of dashes. */
    get batch2Tiles() {
        if (!this.raw?.identity && !this.raw?.power && !this.cameras.length && !this.compressorDuty && !this.radar) return [];
        const duty = this.compressorDuty;
        return [
            { label: t('Mains'), value: this.mains === 'present' ? t('present') : this.mains === 'cut' ? t('CUT — on battery') : '—', tone: this.mains === 'present' ? TONE.OK : this.mains === 'cut' ? TONE.BAD : TONE.UNKNOWN },
            {
                label: t('Compressor duty (1 h)'),
                value: duty ? tc(':pct% · :count cycle|:pct% · :count cycles', duty.cycles1h, { pct: duty.dutyPercent1h }) : '—',
                tone: this.dutyTone,
            },
            ...this.cameraTiles,
            { label: t('Watchdog'), value: this.watchdog ?? '—', tone: this.watchdog ? TONE.INFO : TONE.UNKNOWN },
            ...(this.radar
                ? [{ label: t('Footfall (radar)'), value: t(':hour in 1 h · :day in 24 h', { hour: this.radar.enters1h, day: this.radar.enters24h }), tone: TONE.INFO }]
                : []),
            ...(this.humidity !== null ? [{ label: t('Humidity'), value: `${Math.round(this.humidity)}%`, tone: TONE.INFO }] : []),
        ];
    }
}

/** A finite number, else null — the snapshot sends null for a value the machine could not read. */
function numberOrNull(v) {
    return typeof v === 'number' && Number.isFinite(v) ? v : null;
}
