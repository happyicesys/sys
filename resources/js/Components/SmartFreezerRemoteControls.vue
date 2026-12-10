<template>
  <!--
    Setting/Edit > Smart Freezer > Remote controls (FreezerControlController).

    Every button sends ONE signed FREEZERCTL command over MQTT; the freezer answers with its verdict
    and a fresh status snapshot, which the panel polls for (useFreezerControls). Layout only: the
    transport lives in that composable and the meaning of each field in FreezerStatus, so a field and
    its colour cannot drift between the status grid and the control rows.
  -->
  <div class="sm:col-span-6">
    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
      <header class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 bg-gray-50 px-4 py-3">
        <div class="flex items-center gap-2">
          <h3 class="text-sm font-semibold text-gray-900">{{ $t('Remote controls') }}</h3>
          <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset"
                :class="data.is_online ? 'bg-emerald-50 text-emerald-700 ring-emerald-200' : 'bg-gray-100 text-gray-600 ring-gray-300'">
            <span class="h-1.5 w-1.5 rounded-full" :class="data.is_online ? 'bg-emerald-500' : 'bg-gray-400'"></span>
            {{ data.is_online ? $t('online') : $t('offline') }}
          </span>
          <span v-if="data.last_seen_at" class="text-xs text-gray-500">{{ $t('last seen :ago', { ago: ago(data.last_seen_at) }) }}</span>
        </div>
        <span class="inline-block" v-tooltip="canSync ? '' : blockedReason">
          <Button type="button" class="text-white"
                  :class="canSync ? 'bg-sky-700 hover:bg-sky-800' : 'bg-gray-300 cursor-not-allowed'"
                  :disabled="!canSync" @click.prevent="send('status')">
            <ArrowPathIcon class="mr-1 h-4 w-4" :class="data.pending ? 'animate-spin' : ''" />
            {{ $t('Sync now') }}
          </Button>
        </span>
      </header>

      <div class="space-y-5 p-4 text-sm">
        <p v-if="!loaded" class="text-gray-500">{{ $t('Loading…') }}</p>
        <p v-else-if="!data.supported" class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-inset ring-amber-200">
          {{ $t('This machine\'s app (versionCode :version) is too old for remote controls.', { version: data.apk_version_code ?? $t('unknown') }) }}
        </p>

        <!-- A control the controller owns is accepted by the host and changes nothing: say so first. -->
        <div v-if="loaded && data.supported && status.ignoredControls.length"
             class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-inset ring-amber-200">
          <p v-for="note in status.ignoredControls" :key="note">{{ note }}</p>
        </div>

        <template v-if="loaded">
          <section>
            <header class="flex flex-wrap items-baseline justify-between gap-2">
              <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $t('Current status') }}</h4>
              <span class="text-xs" :class="statusStale ? 'text-amber-700' : 'text-gray-500'">
                <template v-if="!data.status_at">{{ $t('No status yet — press Sync now.') }}</template>
                <template v-else>{{ $t('Reported by the machine :time (:ago)', { time: formatTime(data.status_at), ago: ago(data.status_at) }) }}</template>
              </span>
            </header>

            <div v-if="status.known" class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-6">
              <!-- The one number the cold chain is judged on gets the space, and the colour band. -->
              <div class="col-span-2 rounded-lg border px-4 py-3 ring-1 ring-inset" :class="chamberClasses">
                <div class="flex items-center justify-between gap-2">
                  <div class="text-[11px] font-medium uppercase tracking-wide text-gray-500">{{ $t('Chamber') }}</div>
                  <LinkBulb :link="status.link(status.thermostatLink)" />
                </div>
                <div class="mt-0.5 text-3xl font-semibold tracking-tight text-gray-900">{{ status.chamber.text }}</div>
                <div class="mt-0.5 text-xs text-gray-500">{{ status.chamber.detail }}</div>
              </div>
              <StatusTile v-for="tile in status.tiles" :key="tile.label" v-bind="tile" />
            </div>

            <!-- The bulbs (Brian, 2026-11-10): is each part talking to the app, as at the machine's last report. -->
            <p v-if="status.known" class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500">
              <span class="inline-flex items-center gap-1"><LinkBulb :link="LINK.UP" /> {{ $t('online') }}</span>
              <span class="inline-flex items-center gap-1"><LinkBulb :link="LINK.DOWN" /> {{ $t('offline') }}</span>
              <span class="inline-flex items-center gap-1"><LinkBulb :link="LINK.UNKNOWN" /> {{ $t('not known now') }}</span>
              <span>{{ data.is_online
                ? $t('Each part as the machine last reported it. Parts read through the service provider\'s host show grey while the host is down.')
                : $t('The machine is offline, so no part can be confirmed now.') }}</span>
            </p>

            <p v-if="status.identity" class="mt-2 text-xs text-gray-500">
              {{ $t('Service provider device no.') }} <span class="font-mono text-gray-700">{{ status.identity.deviceNo || '—' }}</span>
              · {{ $t('modem IMEI') }} <span class="font-mono text-gray-700">{{ status.identity.imei || '—' }}</span>
              <template v-if="status.identity.hostVersion"> · {{ $t('host :version', { version: status.identity.hostVersion }) }}</template>
              <template v-if="status.identity.pluginVersion"> · {{ $t('plugin :version', { version: status.identity.pluginVersion }) }}</template>
              <template v-if="status.identity.driverVersion"> · {{ $t('driver :version', { version: status.identity.driverVersion }) }}</template>
            </p>
            <p v-if="status.telemetry" class="mt-2 text-xs leading-relaxed text-gray-500">
              {{ $t('Machine reports on its own: temperature & door every :door, presence every :presence, hardware status every :hardware (and on change), MQTT heartbeat every :heartbeat; temperature excursions are checked every :excursion.', {
                door: everySeconds(status.telemetry.venderSeconds),
                presence: everySeconds(status.telemetry.pSeconds),
                hardware: everySeconds(status.telemetry.statusSeconds),
                heartbeat: everySeconds(status.telemetry.heartbeatSeconds),
                excursion: everySeconds(status.telemetry.excursionSampleSeconds),
              }) }}
            </p>
          </section>

          <!--
            Every row states WHAT IT IS NOW before the buttons that change it (Brian, 2026-09-16):
            pressing On/Off blind is how a cabinet ends up with the compressor left off. The values
            are the machine's last status snapshot, so the header says how old that is.
          -->
          <section v-if="data.can_control && data.supported" class="border-t border-gray-100 pt-4">
            <header class="flex flex-wrap items-baseline justify-between gap-2">
              <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $t('Controls') }}</h4>
              <span class="text-xs" :class="statusStale ? 'text-amber-700' : 'text-gray-500'">
                <template v-if="!data.status_at">{{ $t('Values unknown until the machine reports — press Sync now.') }}</template>
                <template v-else>{{ $t('Values as at :time (:ago)', { time: formatTime(data.status_at), ago: ago(data.status_at) }) }}</template>
              </span>
            </header>
            <p v-if="data.pending" class="mt-1 text-xs text-sky-700">{{ $t('Waiting for the machine to answer the last command…') }}</p>
            <p v-else-if="!data.is_online" class="mt-1 text-xs text-amber-700">
              {{ $t('The machine is offline, so the controls are disabled — a command it never receives would expire unanswered. Press Sync now to check.') }}
            </p>

            <div class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
              <!--
                The order of the machine's own service panel, so staff read one sequence on both screens
                (Brian, 2026-11-05): door, fan, light, volume, temperature, cooling mode, compressor. The
                cameras, log and machine cards have no place on that Control page and follow it.
              -->
              <ControlRow v-if="data.can_door" :label="$t('Door')" :busy="['lock', 'unlock'].includes(busyOp) || lockTest.running" :state="status.doorText" :tone="status.doorTone" danger :reason="blockedReason"
                          :hint="$t('Unlocking here opens the lock with no order, no video and no AI check.')" class="md:col-span-2">
                <ControlButton :disabled="!canSend || lockTest.running" @click="send('lock')">
                  <LockClosedIcon class="mr-1 h-4 w-4" /> {{ $t('Lock') }}
                </ControlButton>
                <ControlButton :disabled="!canSend || lockTest.running"
                               @click="ask('locktest', {}, $t('Test the lock?'), $t('The machine unlocks the door, waits 3 seconds and locks it again, then reports whether the lock really moved. The lid can be lifted during those seconds, so make sure nobody is at the machine or tell whoever is there. The machine refuses while a customer sale is in progress.'), true)">
                  <ArrowPathIcon v-if="lockTest.running" class="mr-1 h-4 w-4 animate-spin" />
                  <WrenchScrewdriverIcon v-else class="mr-1 h-4 w-4" />
                  {{ lockTest.running ? $t('Testing…') : $t('Test lock') }}
                </ControlButton>
                <ControlButton tone="danger" :disabled="!canSend || lockTest.running"
                               @click="ask('unlock', {}, $t('Unlock the door remotely?'), $t('This opens the lock with no order, no video and no AI check — stock taken is not recorded. It is logged with your name. The machine refuses while a customer sale is in progress.'), true)">
                  <LockOpenIcon class="mr-1 h-4 w-4" /> {{ $t('Unlock') }}
                </ControlButton>
              </ControlRow>

              <!-- Test lock's answer (Brian, 2026-11-10): the verdict first, then each step as the host replied. -->
              <div v-if="data.can_door && (lockTest.running || lockTest.verdict)"
                   class="rounded-lg px-3 py-2 text-xs ring-1 ring-inset md:col-span-2" :class="lockTestClasses">
                <p class="flex items-center gap-2 text-sm font-semibold">
                  <ArrowPathIcon v-if="lockTest.running" class="h-4 w-4 animate-spin" />
                  {{ lockTest.running ? $t('Testing the lock… :step', { step: lockTestStepText }) : lockTestTitle }}
                </p>
                <p v-if="!lockTest.running && lockTestDetail" class="mt-0.5">{{ lockTestDetail }}</p>
                <ul v-if="lockTest.steps.length" class="mt-1 space-y-0.5">
                  <li v-for="(step, i) in lockTest.steps" :key="i">
                    {{ lockTestStepName(step.op) }}: <span class="font-semibold">{{ resultLabel(step.status) }}</span>
                    <span v-if="step.message" class="text-gray-600"> — {{ step.message }}</span>
                  </li>
                </ul>
                <p v-if="!lockTest.running && lockTest.at" class="mt-1 text-gray-500">{{ $t('Tested :ago', { ago: ago(new Date(lockTest.at).toISOString()) }) }}</p>
              </div>

              <!--
                How the fan runs, the panel's two Fan buttons. App 36+ reports the mode; choosing it from
                here needs app 49. In both modes the machine stops the fan while the door is unlocked or open.
              -->
              <ControlRow v-if="data.supported_demist_fan" :label="$t('Fan mode')" :busy="busyOp === 'demistmode'" :state="fanModeText" :tone="status.fanMode ? 'info' : 'unknown'"
                          :note="data.supported_demist_mode ? '' : $t('needs app v49')" :hint="fanModeHint" :reason="demistModeBlocked">
                <ControlButton v-for="mode in FAN_MODES" :key="mode.wire" :disabled="!canSendDemistMode" :active="status.fanMode === mode.wire"
                               @click="chooseFanMode(mode.wire)">{{ $t(mode.label) }}</ControlButton>
              </ControlRow>

              <!--
                App 22+: the AG-325's fan output is the demister above the glass lid. The machine runs it in the
                mode above, takes it to remote itself on every press, and turns an Off back on after 30 minutes.
              -->
              <ControlRow v-if="data.supported_demist_fan" :label="$t('Demist fan (glass lid)')" :busy="busyOp === 'fan'" :state="onOff(status.fanOn)" :tone="status.fanOn === false ? 'warn' : boolTone(status.fanOn)"
                          :note="$t('Off lasts 30 min')" :reason="blockedReason">
                <ControlButton :disabled="!canSend" :active="status.fanOn === true" @click="send('fan', { on: true })">{{ $t('On') }}</ControlButton>
                <ControlButton :disabled="!canSend" :active="status.fanOn === false"
                               @click="ask('fan', { on: false }, $t('Turn the demist fan off?'), $t('The glass lid may fog while it is off. The machine turns it back on by itself after 30 minutes.'))">{{ $t('Off') }}</ControlButton>
              </ControlRow>

              <ControlRow v-if="!data.supported_demist_fan" :label="$t('Cabinet fan')" :busy="busyOp === 'fan'" :state="onOff(status.fanOn)" :tone="boolTone(status.fanOn)" :reason="fanBlocked">
                <ControlButton :disabled="!!fanBlocked" :active="status.fanOn === true" @click="send('fan', { on: true })">{{ $t('On') }}</ControlButton>
                <ControlButton :disabled="!!fanBlocked" :active="status.fanOn === false" @click="send('fan', { on: false })">{{ $t('Off') }}</ControlButton>
              </ControlRow>

              <!-- The fan's own control register (风机控制): app v20–21 only; from 22 the demist fan row does it. -->
              <ControlRow v-if="!data.supported_demist_fan" :label="$t('Fan control')" :busy="busyOp === 'fanmode'" :state="modeText(status.fanRemote)" :tone="modeTone(status.fanRemote)"
                          :note="data.supported_thermostat_modes ? '' : $t('needs app v20')" :reason="thermostatModeBlocked">
                <ControlButton :disabled="!canSendThermostatMode" :active="status.fanRemote === false"
                               @click="ask('fanmode', { on: false }, $t('Give the fan back to the controller?'), $t('The controller then runs it off the door switch, and remote on/off stops working.'))">{{ $t('Controller') }}</ControlButton>
                <ControlButton :disabled="!canSendThermostatMode" :active="status.fanRemote === true"
                               @click="ask('fanmode', { on: true }, $t('Take remote control of the fan?'), $t('The controller stops running it off the door switch. Hand it back when you are done. From app v21 the machine hands it back by itself after :minutes minutes.', { minutes: REMOTE_LEASE_MINUTES }))">{{ $t('Remote') }}</ControlButton>
              </ControlRow>

              <!--
                Who decides the charge (app 64+, Brian 2026-11-29): On = Zijia's AI, as always; Off = our own HappyIce AI
                decides, Zijia only as the backup. The freezer holds it; its Freezer care panel switches the same one.
              -->
              <ControlRow v-if="data.supported_provider_ai && allowed('providerai')" :label="$t('Service provider AI recognition')" :busy="busyOp === 'providerai'" :state="onOff(status.providerAi)"
                          :tone="status.providerAi === false ? 'warn' : boolTone(status.providerAi)"
                          :note="status.providerAi === false ? $t('HappyIce AI decides the charge, the service provider only as backup') : $t('The service provider\'s AI decides the charge')"
                          :reason="data.can_door ? blockedReason : $t('Admins only')">
                <ControlButton :disabled="!canSend || !data.can_door" :active="status.providerAi === true" @click="send('providerai', { on: true })">{{ $t('On') }}</ControlButton>
                <ControlButton :disabled="!canSend || !data.can_door" :active="status.providerAi === false"
                               @click="ask('providerai', { on: false }, $t('Let HappyIce AI decide this freezer\'s charges?'), $t('Our own AI on the office Macs then decides what each customer is charged. The service provider\'s AI is only the backup when no Mac answers in time. A person still decides any answer that is unsure, unsigned, or from a session with a camera drop.'))">{{ $t('Off') }}</ControlButton>
              </ControlRow>

              <!--
                The welcome bear's event costume (app 59+, Brian 2026-11-20): Off = the normal bear, On = the
                costume this app build carries. The costume's name comes from the machine's own status.
              -->
              <ControlRow v-if="data.supported_event_costume" :label="$t('Event costume')" :busy="busyOp === 'costume'" :state="onOff(status.eventCostume.on)"
                          :tone="boolTone(status.eventCostume.on)" :note="costumeName" :reason="blockedReason">
                <ControlButton :disabled="!canSend" :active="status.eventCostume.on === true" @click="send('costume', { on: true })">{{ $t('On') }}</ControlButton>
                <ControlButton :disabled="!canSend" :active="status.eventCostume.on === false" @click="send('costume', { on: false })">{{ $t('Off') }}</ControlButton>
              </ControlRow>

              <ControlRow :label="$t('Light')" :busy="busyOp === 'light'" :state="status.lightState || $t('not reported')" :tone="status.lightState ? 'info' : 'unknown'" :reason="blockedReason">
                <ControlButton :disabled="!canSend" @click="send('light', { on: true })">{{ $t('On') }}</ControlButton>
                <ControlButton :disabled="!canSend" @click="send('light', { on: false })">{{ $t('Off') }}</ControlButton>
              </ControlRow>

              <ControlRow :label="$t('Music volume')" :busy="busyOp === 'volume'" :state="status.volume ?? '—'" :tone="volumeTone" :reason="blockedReason">
                <ControlButton :disabled="!canSend"
                               @click="ask('volume', { step: 'mute' }, $t('Mute the machine?'), $t('Mute persists across restarts until someone turns it back up.'))">{{ $t('Mute') }}</ControlButton>
                <ControlButton :disabled="!canSend" @click="send('volume', { step: 'down' })">{{ $t('Down') }}</ControlButton>
                <ControlButton :disabled="!canSend" @click="send('volume', { step: 'up' })">{{ $t('Up') }}</ControlButton>
              </ControlRow>

              <!--
                Setpoint and delta. From app 22 on a BoxSDK 1.2.0 plugin the controller reads both back
                (thermostat.setPoint / delta in the status); otherwise "now" is the last value mark1 got accepted.
              -->
              <div class="rounded-lg border border-gray-200 bg-white p-3">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="text-sm font-medium text-gray-800">{{ $t('Temperature setpoint') }}</span>
                  <StateChip v-if="status.setPoint !== null" :value="fmtC(status.setPoint)" tone="ok" :note="$t('controller reads')" />
                  <StateChip v-else-if="lastSetpoint" :value="lastSetpoint.celsius + ' °C'" tone="info" :note="$t('last sent')" />
                  <StateChip v-else :value="$t('not reported')" tone="unknown" />
                </div>
                <p class="mt-0.5 text-xs text-gray-500">
                  <template v-if="status.setPoint !== null">
                    {{ $t('Read back from the controller · whole °C, :min to :max', { min: data.setpoint.min, max: data.setpoint.max }) }}
                  </template>
                  <template v-else-if="lastSetpoint">
                    {{ lastSetpoint.by
                      ? $t('Set from mark1 :ago by :by · whole °C, :min to :max', { ago: ago(lastSetpoint.at), by: lastSetpoint.by, min: data.setpoint.min, max: data.setpoint.max })
                      : $t('Set from mark1 :ago · whole °C, :min to :max', { ago: ago(lastSetpoint.at), min: data.setpoint.min, max: data.setpoint.max }) }}
                  </template>
                  <template v-else>
                    {{ $t('The controller cannot report its setpoint — chamber is :chamber · whole °C, :min to :max', { chamber: status.chamber.text, min: data.setpoint.min, max: data.setpoint.max }) }}
                  </template>
                </p>
                <div class="mt-2 flex items-center gap-2" v-tooltip="blockedReason">
                  <span class="isolate inline-flex -space-x-px shadow-sm">
                    <ControlButton :disabled="!canSend" @click="setpoint = Math.max(data.setpoint.min, setpoint - 1)">−</ControlButton>
                    <span class="inline-flex w-20 items-center justify-center bg-white px-3 py-1.5 text-sm font-semibold text-gray-900 ring-1 ring-inset ring-gray-300">
                      {{ setpoint }} °C
                    </span>
                    <ControlButton :disabled="!canSend" @click="setpoint = Math.min(data.setpoint.max, setpoint + 1)">+</ControlButton>
                  </span>
                  <ArrowPathIcon v-if="busyOp === 'setpoint'" class="h-4 w-4 animate-spin text-sky-700" />
                  <ControlButton tone="primary" class="rounded-md" :disabled="!canSend"
                                 @click="ask('setpoint', { celsius: setpoint }, $t('Set the temperature controller to :celsius °C?', { celsius: setpoint }), $t('The cabinet will cool to this target until someone changes it. The answer shows what the controller reads back about 10 seconds later.'))">
                    {{ $t('Set') }}
                  </ControlButton>
                </div>
              </div>

              <!-- Delta (C0): the compressor stops at the setpoint and restarts at setpoint + delta. -->
              <div v-if="allowed('delta')" class="rounded-lg border border-gray-200 bg-white p-3">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="text-sm font-medium text-gray-800">{{ $t('Delta (C0)') }}</span>
                  <StateChip v-if="status.delta !== null" :value="fmtC(status.delta)" tone="ok" :note="$t('controller reads')" />
                  <StateChip v-else-if="lastDelta" :value="lastDelta.celsius + ' °C'" tone="info" :note="$t('last sent')" />
                  <StateChip v-else :value="data.supported_delta ? $t('not reported') : $t('needs app v22')" :tone="data.supported_delta ? 'unknown' : 'warn'" />
                </div>
                <p class="mt-0.5 text-xs text-gray-500">
                  {{ $t('Compressor stops at the setpoint and starts again once the chamber has warmed by the delta') }}<template v-if="restartAt !== null"> {{ $t('— now at') }} <span class="font-semibold text-gray-700">{{ fmtC(restartAt) }}</span></template> · {{ $t('whole °C, :min to :max', { min: data.delta.min, max: data.delta.max }) }}
                </p>
                <div class="mt-2 flex items-center gap-2" v-tooltip="deltaBlocked">
                  <span class="isolate inline-flex -space-x-px shadow-sm">
                    <ControlButton :disabled="!canSendDelta" @click="delta = Math.max(data.delta.min, delta - 1)">−</ControlButton>
                    <span class="inline-flex w-20 items-center justify-center bg-white px-3 py-1.5 text-sm font-semibold text-gray-900 ring-1 ring-inset ring-gray-300">
                      {{ delta }} °C
                    </span>
                    <ControlButton :disabled="!canSendDelta" @click="delta = Math.min(data.delta.max, delta + 1)">+</ControlButton>
                  </span>
                  <ArrowPathIcon v-if="busyOp === 'delta'" class="h-4 w-4 animate-spin text-sky-700" />
                  <ControlButton tone="primary" class="rounded-md" :disabled="!canSendDelta"
                                 @click="ask('delta', { celsius: delta }, $t('Set the delta to :celsius °C?', { celsius: delta }), deltaDetail)">
                    {{ $t('Set') }}
                  </ControlButton>
                </div>
              </div>

              <!--
                Daily setpoint plan (night setback, pre-cool). mark1 sends each entry as an ordinary
                Setpoint command at its time, so every run shows in the timeline with the machine's
                verdict. The controller cannot read its setpoint back: the chamber is the proof.
              -->
              <div class="rounded-lg border border-gray-200 bg-white p-3 md:col-span-2">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="text-sm font-medium text-gray-800">{{ $t('Setpoint schedule') }}</span>
                  <StateChip :value="activeSchedule ? $t(':count active', { count: activeSchedule }) : $t('none')" :tone="activeSchedule ? 'info' : 'unknown'" />
                </div>
                <p class="mt-0.5 text-xs text-gray-500">{{ $t('Every day, Singapore time. An entry more than 15 min late (machine busy or offline) waits for the next day.') }}</p>
                <ul v-if="(data.schedule || []).length" class="mt-2 divide-y divide-gray-100 text-xs">
                  <li v-for="entry in data.schedule" :key="entry.id" class="flex flex-wrap items-center gap-2 py-1.5">
                    <span class="w-12 font-mono font-semibold" :class="entry.is_active ? 'text-gray-900' : 'text-gray-400 line-through'">{{ entry.run_at }}</span>
                    <span class="w-14" :class="entry.is_active ? 'text-gray-900' : 'text-gray-400'">{{ entry.celsius }} °C</span>
                    <span class="flex-1 text-gray-500">
                      <template v-if="entry.last_run_on">{{ $t('last :date', { date: entry.last_run_on }) }}<template v-if="entry.last_status"> · {{ resultLabel(entry.last_status) }}</template></template>
                      <template v-else>{{ $t('not run yet') }}</template>
                      <template v-if="entry.created_by"> · {{ $t('added by :name', { name: entry.created_by }) }}</template>
                    </span>
                    <button type="button" class="text-sky-700 hover:underline disabled:text-gray-300" :disabled="scheduleBusy"
                            @click="toggleSchedule(entry)">{{ entry.is_active ? $t('Pause') : $t('Resume') }}</button>
                    <button type="button" class="text-red-600 hover:underline disabled:text-gray-300" :disabled="scheduleBusy"
                            @click="removeSchedule(entry)">{{ $t('Remove') }}</button>
                  </li>
                </ul>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                  <input v-model="newSchedule.run_at" type="time" class="rounded-md border-gray-300 py-1 text-xs" />
                  <input v-model.number="newSchedule.celsius" type="number" :min="data.setpoint.min" :max="data.setpoint.max" step="1"
                         class="w-20 rounded-md border-gray-300 py-1 text-xs" /> °C
                  <ControlButton tone="primary" class="rounded-md" :disabled="scheduleBusy || !newSchedule.run_at" @click="addSchedule">{{ $t('Add') }}</ControlButton>
                  <span v-if="scheduleError" class="text-red-600">{{ scheduleError }}</span>
                </div>
              </div>

              <ControlRow v-if="allowed('comprmode')" :label="$t('Compressor control')" :busy="busyOp === 'comprmode'" :state="modeText(status.compressorRemote)" :tone="modeTone(status.compressorRemote)"
                          :note="data.supported_thermostat_modes ? '' : $t('needs app v20')" :reason="thermostatModeBlocked">
                <ControlButton :disabled="!canSendThermostatMode" :active="status.compressorRemote === false"
                               @click="ask('comprmode', { on: false }, $t('Give the compressor back to the controller?'), $t('The controller then runs it from its own setpoint and differential, and remote on/off stops working.'))">{{ $t('Controller') }}</ControlButton>
                <ControlButton :disabled="!canSendThermostatMode" :active="status.compressorRemote === true"
                               @click="ask('comprmode', { on: true }, $t('Take remote control of the compressor?'), $t('The controller stops cycling it on its own. Hand it back when you are done, or the cabinet will not hold temperature. From app v21 the machine hands it back by itself after :minutes minutes.', { minutes: REMOTE_LEASE_MINUTES }))">{{ $t('Remote') }}</ControlButton>
              </ControlRow>

              <!--
                App 40+: Off asks how long (0.5–12 h). The machine takes the compressor to remote itself, keeps
                it off for that long instead of its 30-minute remote limit, then gives it back to the controller,
                which starts it from the setpoint. On, or Compressor control → Controller, ends it sooner.
              -->
              <ControlRow v-if="allowed('compressor')" :label="$t('Compressor')" :busy="busyOp === 'compressor'" :state="onOff(status.compressorOn)" :tone="boolTone(status.compressorOn)"
                          :note="offUntilNote" :reason="compressorRowReason">
                <ControlButton :disabled="!!compressorBlocked" :active="status.compressorOn === true"
                               @click="ask('compressor', { on: true }, $t('Switch the compressor on?'), offUntil ? $t('Overrides the controller until it switches again. This also ends the timed Off.') : $t('Overrides the controller until it switches again.'))">{{ $t('On') }}</ControlButton>
                <ControlButton v-if="data.supported_timed_off" :disabled="!canSend" :active="status.compressorOn === false"
                               @click="openTimedOff">{{ $t('Off…') }}</ControlButton>
                <ControlButton v-else :disabled="!!compressorBlocked" :active="status.compressorOn === false"
                               @click="ask('compressor', { on: false }, $t('Switch the compressor off?'), $t('The chamber will warm until the controller switches it back on. The machine hands it back to the controller after :minutes minutes; a chosen duration needs app v40.', { minutes: REMOTE_LEASE_MINUTES }))">{{ $t('Off') }}</ControlButton>
              </ControlRow>

              <!--
                Cameras get their own card: a photo is the one control whose answer is a picture, so
                the newest shot of EACH camera lives on the page instead of behind a button. Each
                camera carries its own Take photo underneath, because a still costs the machine ~10-25 s
                and ~0.1 MB of its 4G data — asking for the one view you actually want is the cheap
                case, and the freezer answers one command at a time anyway. Clicking a tile opens
                that view full size with its own history.
              -->
              <div class="rounded-lg border border-gray-200 bg-white p-3 md:col-span-2">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="text-sm font-medium text-gray-800">{{ $t('Cameras') }}</span>
                  <StateChip v-if="!data.supported_batch2" :value="$t('needs app v14')" tone="warn" />
                  <StateChip v-else-if="status.cameras.length" :value="cameraSummary" :tone="cameraTone" />
                </div>
                <p class="mt-0.5 text-xs text-gray-500">
                  {{ $t('The cabinet\'s own cameras — the newest shot of each. Click a photo for that camera\'s history.') }}
                </p>
                <div class="mt-2 flex flex-wrap gap-3" v-tooltip="batch2Blocked">
                  <div v-for="tile in cameraTiles" :key="tile.id" class="w-28">
                    <button
                      v-if="tile.photo"
                      type="button"
                      class="block w-full overflow-hidden rounded-md border border-gray-200 hover:border-sky-500 focus:outline-none"
                      @click="openPhoto(tile.photo)"
                    >
                      <img :src="tile.photo.thumb_url || tile.photo.url" :alt="tile.label" class="h-16 w-28 object-cover" loading="lazy" />
                    </button>
                    <div v-else class="flex h-16 w-28 items-center justify-center rounded-md border border-dashed border-gray-300 text-[11px] text-gray-400">
                      {{ $t('No photo yet') }}
                    </div>
                    <p class="mt-1 flex items-center gap-1 text-[11px] text-gray-600" :title="tile.label">
                      <LinkBulb v-if="tile.link" :link="tile.link" />
                      <span class="truncate">{{ tile.label }}</span>
                    </p>
                    <p v-if="tile.photo" class="text-[11px] text-gray-400">{{ ago(tile.photo.taken_at) }}</p>
                    <ControlButton
                      class="mt-1 w-full justify-center rounded-md !px-2 !py-1 !text-[11px]"
                      :disabled="!canSendBatch2"
                      @click="takePhoto(tile.id)"
                    >
                      <ArrowPathIcon v-if="takingCamera === tile.id" class="mr-1 h-3 w-3 animate-spin" />
                      {{ takingCamera === tile.id ? $t('Taking…') : $t('Take photo') }}
                    </ControlButton>
                  </div>
                </div>
              </div>

              <div v-if="allowed('logs')" class="rounded-lg border border-gray-200 bg-white p-3 md:col-span-2">
                <div class="text-sm font-medium text-gray-800">{{ $t('Machine log') }}</div>
                <p class="mt-0.5 text-xs text-gray-500">
                  {{ $t('Kept on the machine for about a day; the host\'s own lines are included when READ_LOGS was granted at install.') }}
                </p>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-gray-600" v-tooltip="blockedReason">
                  <label>{{ $t('last') }}
                    <input v-model.number="logPull.minutes" type="number" :min="data.log_pull?.minutes.min" :max="data.log_pull?.minutes.max"
                           class="ml-1 w-20 rounded-md border-gray-300 py-1 text-xs" /> {{ $t('min') }}</label>
                  <label>{{ $t('up to') }}
                    <input v-model.number="logPull.lines" type="number" :min="data.log_pull?.lines.min" :max="data.log_pull?.lines.max" step="100"
                           class="ml-1 w-24 rounded-md border-gray-300 py-1 text-xs" /> {{ $t('lines') }}</label>
                  <label>{{ $t('containing') }}
                    <input v-model.trim="logPull.grep" type="text" maxlength="64" :placeholder="$t('e.g. Ag325, SERVICE-MODE, camera')"
                           class="ml-1 w-56 rounded-md border-gray-300 py-1 text-xs" /></label>
                  <ArrowPathIcon v-if="busyOp === 'logs'" class="h-4 w-4 animate-spin text-sky-700" />
                  <ControlButton tone="primary" class="rounded-md" :disabled="!canSend"
                                 @click="send('logs', { minutes: logPull.minutes, lines: logPull.lines, grep: logPull.grep || undefined })">
                    <DocumentArrowDownIcon class="mr-1 h-4 w-4" /> {{ $t('Pull logs') }}
                  </ControlButton>
                </div>
              </div>

              <!--
                APK v14: the machine itself. Read-only probes first (self-check, photo, diagnostics),
                the two that drop the app or the box behind a confirm, and the raw SDK call last —
                a research tool, superadmin only, with the same bounds the device enforces.
              -->
              <div class="rounded-lg border border-gray-200 bg-white p-3 md:col-span-2">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="text-sm font-medium text-gray-800">{{ $t('Machine') }}</span>
                  <StateChip v-if="!data.supported_batch2" :value="$t('needs app v14')" tone="warn" />
                </div>
                <p class="mt-0.5 text-xs text-gray-500">
                  {{ $t('Self-check and diagnostics read; Beep sounds the machine so someone on site can find it; restart and reboot are refused by the machine while a sale is in progress.') }}
                </p>
                <div class="mt-2 flex flex-wrap items-center gap-2" v-tooltip="batch2Blocked">
                  <ControlButton tone="primary" class="rounded-md" :disabled="!canSendBatch2" @click="send('selfcheck')">
                    <ArrowPathIcon v-if="busyOp === 'selfcheck'" class="mr-1 h-4 w-4 animate-spin" /> {{ $t('Self-check') }}
                  </ControlButton>
                  <span v-if="allowed('diag')" class="isolate inline-flex -space-x-px shadow-sm">
                    <select v-model="diagProbe" class="rounded-l-md border-gray-300 py-1.5 text-xs" :disabled="!canSendBatch2">
                      <option v-for="(label, key) in data.diag_probes || {}" :key="key" :value="key">{{ label }}</option>
                    </select>
                    <ControlButton class="rounded-r-md" :disabled="!canSendBatch2" @click="send('diag', { probe: diagProbe })">
                      <ArrowPathIcon v-if="busyOp === 'diag'" class="mr-1 h-4 w-4 animate-spin" /> {{ $t('Run diagnostics') }}
                    </ControlButton>
                  </span>
                  <span class="isolate inline-flex -space-x-px shadow-sm">
                    <select v-model.number="beepSeconds" class="rounded-l-md border-gray-300 py-1.5 text-xs" :disabled="!canSendBatch2">
                      <option v-for="s in beepChoices" :key="s" :value="s">{{ s }} s</option>
                    </select>
                    <ControlButton class="rounded-r-md" :disabled="!canSendBatch2" @click="send('beep', { seconds: beepSeconds })">
                      <ArrowPathIcon v-if="busyOp === 'beep'" class="mr-1 h-4 w-4 animate-spin" /> {{ $t('Beep') }}
                    </ControlButton>
                  </span>
                  <ControlButton :disabled="!canSendBatch2"
                                 @click="ask('restart', {}, $t('Restart the kiosk app?'), $t('The app relaunches in a few seconds and reports a boot event when it is back. The machine refuses while a sale is in progress.'))">
                    <ArrowPathIcon v-if="busyOp === 'restart'" class="mr-1 h-4 w-4 animate-spin" /> {{ $t('Restart app') }}
                  </ControlButton>
                  <ControlButton v-if="allowed('reboot')" tone="danger" :disabled="!canSendBatch2"
                                 @click="ask('reboot', {}, $t('Reboot the whole box?'), $t('Android restarts; the kiosk is back in about a minute and reports a boot event. The machine refuses while a sale is in progress.'), true)">
                    <ArrowPathIcon v-if="busyOp === 'reboot'" class="mr-1 h-4 w-4 animate-spin" /> {{ $t('Reboot Android') }}
                  </ControlButton>
                </div>
                <div v-if="data.can_sdk_raw && allowed('sdkcall')" class="mt-3 border-t border-dashed border-gray-200 pt-2">
                  <div class="text-xs font-medium text-gray-700">{{ $t('Raw SDK call') }} <span class="font-normal text-gray-500">{{ $t('— superadmin · what the host\'s plugin answers to an action name; e.g.') }} <code>thermostatControl</code> {{ $t('with') }} <code>{"key":"fanMode","value":1}</code></span></div>
                  <div class="mt-1 flex flex-wrap items-center gap-2" v-tooltip="batch2Blocked">
                    <input v-model.trim="sdkCall.action" type="text" maxlength="40" :placeholder="$t('action')" pattern="[A-Za-z][A-Za-z0-9_]{2,39}"
                           class="w-44 rounded-md border-gray-300 py-1 font-mono text-xs" :disabled="!canSendBatch2" />
                    <input v-model.trim="sdkCall.params" type="text" maxlength="512" placeholder='{"doorId":1}'
                           class="w-80 rounded-md border-gray-300 py-1 font-mono text-xs" :disabled="!canSendBatch2" />
                    <ControlButton tone="danger" class="rounded-md" :disabled="!canSendBatch2 || !sdkCall.action"
                                   @click="ask('sdkcall', { action: sdkCall.action, params: sdkCall.params || '{}' }, $t('Send raw action :action?', { action: sdkCall.action }), $t('This hands the action straight to the service provider\'s host. Whatever it does, it does — the reply is shown in the timeline.'), true)">
                      <ArrowPathIcon v-if="busyOp === 'sdkcall'" class="mr-1 h-4 w-4 animate-spin" /> {{ $t('Send') }}
                    </ControlButton>
                  </div>
                </div>
              </div>
            </div>
          </section>

          <section v-if="data.commands.length" class="border-t border-gray-100 pt-4">
            <CommandTimeline :vend-id="vendId" :commands="data.commands" :total="data.total" :wide="limit >= 200" @limit="setLimit" />
          </section>
        </template>
      </div>
    </div>

    <Teleport to="body">
      <CameraPhotoDialog
        :open="cameraOpen"
        :photos="data.photos || []"
        :cameras="cameraChoices"
        :camera-id="cameraOpenCam"
        :can-take="canSendBatch2"
        :busy="busyOp === 'photo'"
        :blocked-reason="batch2Blocked"
        :initial-photo-id="cameraOpenId"
        @take="(id) => send('photo', { cameraId: id })"
        @close="cameraOpen = false"
      />
      <Modal :open="timedOff.open" @modalClose="timedOff.open = false">
        <template #header><span class="font-semibold text-black">{{ $t('Switch the compressor off') }}</span></template>
        <template #default>
          <label class="block text-sm text-gray-700">
            {{ $t('Turn back on after') }}
            <select v-model.number="timedOff.minutes" class="ml-2 rounded-md border-gray-300 py-1 text-sm">
              <option v-for="m in data.compressor_off_minutes || []" :key="m" :value="m">{{ hoursLabel(m) }}</option>
            </select>
          </label>
          <p class="mt-2 text-sm text-gray-700">
            {{ $t('Back on at about') }} <span class="font-semibold">{{ backOnAt }}</span>. {{ $t('The chamber warms while it is off. Then the controller takes the compressor back and starts it from its setpoint.') }}
          </p>
          <p class="mt-1 text-xs text-gray-500">{{ $t('Pressing On, or Compressor control → Controller, ends it sooner. A restart of the machine keeps the time.') }}</p>
          <div class="mt-4 flex justify-end space-x-2">
            <Button type="button" class="bg-gray-200 hover:bg-gray-300 text-gray-800" @click.prevent="timedOff.open = false">{{ $t('Cancel') }}</Button>
            <Button type="button" class="bg-red-600 hover:bg-red-700 text-white" :disabled="!timedOff.minutes" @click.prevent="sendTimedOff">
              {{ $t('Off for :duration', { duration: hoursLabel(timedOff.minutes) }) }}
            </Button>
          </div>
        </template>
      </Modal>
      <Modal :open="!!confirm" @modalClose="confirm = null">
        <template #header><span class="font-semibold text-black">{{ confirm?.title }}</span></template>
        <template #default>
          <p class="text-sm text-gray-700">{{ confirm?.detail }}</p>
          <div class="mt-4 flex justify-end space-x-2">
            <Button type="button" class="bg-gray-200 hover:bg-gray-300 text-gray-800" @click.prevent="confirm = null">{{ $t('Cancel') }}</Button>
            <Button type="button" class="text-white" :class="confirm?.danger ? 'bg-red-600 hover:bg-red-700' : 'bg-sky-700 hover:bg-sky-800'"
                    @click.prevent="confirmSend">{{ $t('Yes, send') }}</Button>
          </div>
        </template>
      </Modal>
    </Teleport>
  </div>
</template>

<script setup>
import Button from '@/Components/Button.vue'
import Modal from '@/Components/Modal.vue'
import CameraPhotoDialog from '@/Components/SmartFreezer/CameraPhotoDialog.vue'
import CommandTimeline from '@/Components/SmartFreezer/CommandTimeline.vue'
import ControlButton from '@/Components/SmartFreezer/ControlButton.vue'
import ControlRow from '@/Components/SmartFreezer/ControlRow.vue'
import StateChip from '@/Components/SmartFreezer/StateChip.vue'
import StatusTile from '@/Components/SmartFreezer/StatusTile.vue'
import LinkBulb from '@/Components/SmartFreezer/LinkBulb.vue'
import { ArrowPathIcon, DocumentArrowDownIcon, LockClosedIcon, LockOpenIcon, WrenchScrewdriverIcon } from '@heroicons/vue/20/solid'
import { computed, ref } from 'vue'
import moment from 'moment'
import { t, tk } from '@/i18n'
import { resultLabel, useFreezerControls } from '@/composables/useFreezerControls'
import { boolTone, CAMERA_VIEW_NAMES, cameraLabel, cameraOnline, everySeconds, LINK, modeText, modeTone, onOff, TONE } from '@/support/freezerStatus'

const props = defineProps({
  vendId: { type: Number, required: true },
})

const { data, status, loaded, busyOp, canSend, canSync, blockedReason, statusStale, lastSetpoint, limit, now, load, send, setLimit, whenLoaded, lockTest, runLockTest } =
  useFreezerControls(props.vendId)

const confirm = ref(null)
// An operator (2026-12-10) gets the everyday controls only; the server names them in `allowed_ops`
// (null = HappyIce staff, every control) and refuses the rest.
const allowed = (op) => !data.value.allowed_ops || data.value.allowed_ops.includes(op)
const setpoint = ref(-18)
const delta = ref(3)
const logPull = ref({ minutes: 60, lines: 5000, grep: '' })
const cameraOpen = ref(false)
const cameraOpenId = ref(null)
const cameraOpenCam = ref(3)

/**
 * Opens one camera's window on the thumbnail that was clicked. The dialog has no picker of its own,
 * so the tile is the only place the view is chosen.
 */
function openPhoto(photo) {
  cameraOpenCam.value = photo?.camera_id ?? cameraChoices.value[0]?.id ?? 0
  cameraOpenId.value = photo?.id ?? null
  cameraOpen.value = true
}

/**
 * One tile per camera the machine lists — its newest shot, or an empty frame — so every view has
 * its own Take photo underneath and the card always reads Real-Front / Top / Customer. A camera that
 * only appears in stored photos (the machine no longer lists it) keeps a tile of its own rather
 * than losing its history silently.
 */
const cameraTiles = computed(() => {
  const photos = data.value.photos || []
  const tiles = cameraChoices.value.map((cam) => ({
    id: cam.id,
    label: cam.label,
    link: cam.link,
    photo: photos.find((p) => p.camera_id === cam.id) || null,
  }))
  const known = new Set(tiles.map((t) => t.id))
  for (const photo of photos) {
    if (known.has(photo.camera_id)) continue
    known.add(photo.camera_id)
    tiles.push({ id: photo.camera_id, label: t('cam :id', { id: photo.camera_id }), photo })
  }
  return tiles
})

/**
 * Which camera is being photographed right now, so only that tile spins. The machine answers one
 * command at a time, so there is at most one: the outstanding photo command mark1 sent, falling
 * back to the tile just pressed for the moment before the first poll sees it.
 */
const pressedCamera = ref(null)
const takingCamera = computed(() => {
  if (busyOp.value !== 'photo') return null
  const outstanding = (data.value.commands || []).find((c) => c.op === 'photo' && c.status === 'pending')
  return outstanding ? Number(outstanding.args?.cameraId ?? -1) : pressedCamera.value
})

/** Asks one camera for a still, remembering which tile was pressed so it alone shows the spinner. */
function takePhoto(cameraId) {
  pressedCamera.value = cameraId
  send('photo', { cameraId })
}

/** Which camera is down, by name — "2/3 online" never said which (Brian, 2026-11-10). */
const cameraSummary = computed(() => {
  const down = status.value.cameras.map((c, i) => (cameraOnline(c) ? null : CAMERA_VIEW_NAMES[i] ? t(CAMERA_VIEW_NAMES[i]) : t('Camera :id', { id: c.id }))).filter(Boolean)
  return down.length ? t(':cameras offline', { cameras: down.join(', ') }) : t('all online')
})
const cameraTone = computed(() => {
  const cams = status.value.cameras
  return cams.length && cams.every(cameraOnline) ? 'ok' : 'bad'
})
const diagProbe = ref('system')
const sdkCall = ref({ action: '', params: '' })
const beepSeconds = ref(3)
const beepChoices = computed(() => Array.from({ length: data.value.beep_seconds_max || 10 }, (_, i) => i + 1))

const newSchedule = ref({ run_at: '22:00', celsius: -20 })
const scheduleBusy = ref(false)
const scheduleError = ref('')
const activeSchedule = computed(() => (data.value.schedule || []).filter((s) => s.is_active).length)

async function scheduleCall(fn) {
  scheduleBusy.value = true
  scheduleError.value = ''
  try {
    await fn()
    await load()
  } catch (e) {
    const errors = e.response?.data?.errors
    scheduleError.value = errors ? Object.values(errors).flat()[0] : e.response?.data?.message || t('Could not save the schedule.')
  } finally {
    scheduleBusy.value = false
  }
}

function addSchedule() {
  scheduleCall(() => axios.post(`/vends/${props.vendId}/freezer-controls/schedules`, { ...newSchedule.value }))
}

function toggleSchedule(entry) {
  scheduleCall(() => axios.patch(`/vends/${props.vendId}/freezer-controls/schedules/${entry.id}`, { is_active: !entry.is_active }))
}

function removeSchedule(entry) {
  if (!window.confirm(t('Remove the :time entry (:celsius °C)?', { time: entry.run_at, celsius: entry.celsius }))) return
  scheduleCall(() => axios.delete(`/vends/${props.vendId}/freezer-controls/schedules/${entry.id}`))
}

/** The second batch of controls needs app v14 on top of everything `canSend` checks. */
const canSendBatch2 = computed(() => canSend.value && !!data.value.supported_batch2)
/**
 * Compressor / fan control mode (the AG-325's own registers) needs app v20. Before it, "Remote" on the
 * compressor reached the SDK's cool/heat call instead — never send it there.
 */
const canSendThermostatMode = computed(() => canSend.value && !!data.value.supported_thermostat_modes)
const thermostatModeBlocked = computed(() => (blockedReason.value ? blockedReason.value : data.value.supported_thermostat_modes ? '' : t("This machine's app is older than v20; compressor and fan control need the update.")))

/** Delta (C0) needs app v22 (BoxSDK 1.2.0); before it the op is unknown to the machine. */
const canSendDelta = computed(() => canSend.value && !!data.value.supported_delta)
const deltaBlocked = computed(() => (blockedReason.value ? blockedReason.value : data.value.supported_delta ? '' : t("This machine's app is older than v22; delta needs the update.")))
const lastDelta = computed(() => data.value.delta?.last ?? null)

/** Where the compressor restarts now, from the controller's own read-back only. */
const restartAt = computed(() => (status.value.setPoint !== null && status.value.delta !== null ? status.value.setPoint + status.value.delta : null))
const deltaDetail = computed(() => {
  const sp = status.value.setPoint
  return sp !== null
    ? t('After stopping at the setpoint, the compressor waits until the chamber has warmed by this much. With the setpoint at :setpoint, the compressor would restart at :restart. A bigger delta means fewer compressor starts and a wider temperature swing.', { setpoint: fmtC(sp), restart: fmtC(sp + delta.value) })
    : t('After stopping at the setpoint, the compressor waits until the chamber has warmed by this much. A bigger delta means fewer compressor starts and a wider temperature swing.')
})

/** One decimal, as the controller reports it (0.1 °C registers). */
function fmtC(c) {
  return (Math.round(c * 10) / 10).toFixed(1) + ' °C'
}

/** Minutes a remote mode lasts before app v21+ hands it back to the controller (ThermostatModeGuard on the APK). */
const REMOTE_LEASE_MINUTES = 30

/**
 * On/off only reaches the relay while that output is in remote mode; in Controller the AG-325 ignores
 * it. Same rule the machine's own service panel applies, so both screens grey out the same buttons.
 */
const compressorBlocked = computed(() => blockedReason.value || (status.value.compressorRemote === false ? t('The controller owns the compressor — set Compressor control to Remote first.') : ''))

/** The timed compressor Off (app 40+): the chooser, and when a running one ends. */
const timedOff = ref({ open: false, minutes: 60 })
const offUntil = computed(() => {
  const until = status.value.compressorOffUntil
  return until !== null && until > now.value ? until : null
})
const offUntilNote = computed(() => (offUntil.value ? t('off until :time', { time: moment(offUntil.value).format('ddd HH:mm') }) : ''))
/** Off works in either mode from app 40 (the machine takes the compressor to remote), so only On is held back. */
const compressorRowReason = computed(() => (data.value.supported_timed_off && !blockedReason.value && compressorBlocked.value
  ? t('On needs Compressor control set to Remote. Off works either way.')
  : compressorBlocked.value))
const backOnAt = computed(() => moment(now.value + (timedOff.value.minutes || 0) * 60000).format('ddd HH:mm'))

function hoursLabel(minutes) {
  if (minutes === 30) return t('0.5 hour')
  return minutes === 60 ? t('1 hour') : t(':hours hours', { hours: minutes / 60 })
}

function openTimedOff() {
  timedOff.value = { open: true, minutes: timedOff.value.minutes || 60 }
}

function sendTimedOff() {
  const minutes = timedOff.value.minutes
  timedOff.value.open = false
  if (minutes) send('compressor', { on: false, minutes })
}

/** The two modes, as the APK names them (DemistFanMode) and as its panel words them. */
const FAN_MODES = [
  { wire: 'always', label: tk('Always run') },
  { wire: 'cycle5', label: tk('5 min on · 5 min off') },
]
const fanModeText = computed(() => {
  const mode = FAN_MODES.find((m) => m.wire === status.value.fanMode)
  return mode ? t(mode.label) : t('not reported')
})
const fanModeHint = computed(() => (status.value.fanStoppedByDoor
  ? t('Stopped now: the door is unlocked or open.')
  : t('In both modes the fan stops while the door is unlocked or open.')))
const canSendDemistMode = computed(() => canSend.value && !!data.value.supported_demist_mode)
const demistModeBlocked = computed(() => (blockedReason.value ? blockedReason.value : data.value.supported_demist_mode ? '' : t("This machine's app is older than v49; choosing the fan mode needs the update.")))

/** The costume this machine's app build carries, capitalised ("Christmas"); "—" when it carries none. */
const costumeName = computed(() => {
  const name = status.value.eventCostume.name
  return name ? name.charAt(0).toUpperCase() + name.slice(1) : '—'
})

/** The chosen mode is inert, as on the panel: pressing it again would only restart the cycle. */
function chooseFanMode(mode) {
  if (status.value.fanMode !== mode) send('demistmode', { mode })
}

const fanBlocked = computed(() => blockedReason.value || (status.value.fanRemote === false ? t('The controller owns the fan (door switch) — set Fan control to Remote first.') : ''))
const batch2Blocked = computed(() => (blockedReason.value ? blockedReason.value : data.value.supported_batch2 ? '' : t("This machine's app is older than v14; these controls need the update.")))

/** Cameras as the machine listed them in its last status, else the ids Zijia's boards usually carry. */
const cameraChoices = computed(() => {
  const listed = status.value.cameras
  if (listed.length) return listed.map((c, i) => ({ id: c.id, label: cameraOnline(c) ? cameraLabel(c, i) : t(':camera — offline', { camera: cameraLabel(c, i) }), link: status.value.link(status.value.throughHost(status.value.cameraLink(c))) }))
  // Nothing reported yet: offer the ids these boards use, named by the same order.
  return [3, 4, 5].map((id, i) => ({ id, label: cameraLabel({ id }, i) }))
})

// Open the stepper on the last setpoint we set, so "Set" without touching it is a no-op rather than
// a silent jump to the -18 default; the log-pull boxes start on the server's documented defaults.
whenLoaded((payload) => {
  // Prefer what the controller reads back; else the last value mark1 got accepted.
  const t = payload.status?.thermostat ?? (typeof payload.status === 'string' ? JSON.parse(payload.status)?.thermostat : null)
  if (typeof t?.setPoint === 'number') setpoint.value = Math.round(t.setPoint)
  else if (payload.setpoint?.last) setpoint.value = payload.setpoint.last.celsius
  if (typeof t?.delta === 'number') delta.value = Math.round(t.delta)
  else if (payload.delta?.last) delta.value = payload.delta.last.celsius
  if (payload.log_pull) logPull.value = { minutes: payload.log_pull.minutes.default, lines: payload.log_pull.lines.default, grep: '' }
})

const CHAMBER_CLASSES = {
  [TONE.OK]: 'border-emerald-200 bg-emerald-50 ring-emerald-100',
  [TONE.WARN]: 'border-amber-200 bg-amber-50 ring-amber-100',
  [TONE.BAD]: 'border-red-200 bg-red-50 ring-red-100',
  [TONE.UNKNOWN]: 'border-gray-200 bg-gray-50 ring-gray-100',
}
const chamberClasses = computed(() => CHAMBER_CLASSES[status.value.chamber.tone] || CHAMBER_CLASSES[TONE.UNKNOWN])
const volumeTone = computed(() => (status.value.volume === 0 ? TONE.WARN : status.value.volume === null ? TONE.UNKNOWN : TONE.INFO))

function ask(op, args, title, detail, danger = false) {
  confirm.value = { op, args, title, detail, danger }
}

function confirmSend() {
  const pending = confirm.value
  confirm.value = null
  if (!pending) return
  // Test lock is three commands run by the page, not one op the machine knows.
  if (pending.op === 'locktest') runLockTest()
  else send(pending.op, pending.args)
}

const LOCK_TEST_STEPS = {
  unlock: tk('Unlock'),
  pause: tk('Waiting 3 s'),
  lock: tk('Lock'),
  status: tk('Reading the lock back'),
}
function lockTestStepName(op) {
  return LOCK_TEST_STEPS[op] ? t(LOCK_TEST_STEPS[op]) : op
}
const lockTestStepText = computed(() => (lockTest.value.step ? lockTestStepName(lockTest.value.step) + '…' : ''))

const LOCK_TEST_RESULTS = {
  ok: { title: tk('Lock OK — it opened and locked again.'), classes: 'bg-emerald-50 text-emerald-800 ring-emerald-200' },
  stuck_locked: { title: tk('Lock STUCK — it would not open.'), detail: tk('The host could not pull the latch. Customers who pay will not get the door open. Check the lock and its cable.'), classes: 'bg-red-50 text-red-800 ring-red-200' },
  stuck_open: { title: tk('Lock STUCK OPEN — it did not lock again.'), detail: tk('The door may be unlocked now. Send Lock again, and send someone to the machine if it still reads unlocked.'), classes: 'bg-red-50 text-red-800 ring-red-200' },
  busy: { title: tk('Not tested — a customer sale is in progress.'), detail: tk('Try again once the sale has finished.'), classes: 'bg-amber-50 text-amber-800 ring-amber-200' },
  no_answer: { title: tk('No answer from the machine.'), detail: tk('Nothing is known about the lock. Check that the machine is online and try again.'), classes: 'bg-amber-50 text-amber-800 ring-amber-200' },
  unclear: { title: tk('Result unclear.'), detail: tk('The host gave an answer that does not prove either way. Read the steps below, or test again.'), classes: 'bg-amber-50 text-amber-800 ring-amber-200' },
  error: { title: tk('The test could not run.'), classes: 'bg-amber-50 text-amber-800 ring-amber-200' },
}
const lockTestResult = computed(() => LOCK_TEST_RESULTS[lockTest.value.verdict?.result] || LOCK_TEST_RESULTS.unclear)
const lockTestTitle = computed(() => t(lockTestResult.value.title))
const lockTestDetail = computed(() => lockTest.value.verdict?.text || (lockTestResult.value.detail ? t(lockTestResult.value.detail) : ''))
const lockTestClasses = computed(() => (lockTest.value.running ? 'bg-sky-50 text-sky-800 ring-sky-200' : lockTestResult.value.classes))

function formatTime(iso) {
  return iso ? moment(iso).format('DD MMM HH:mm:ss') : ''
}

function ago(iso) {
  return iso ? moment(iso).from(moment(now.value)) : ''
}
</script>
