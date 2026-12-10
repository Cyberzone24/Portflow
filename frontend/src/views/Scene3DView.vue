<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { ArrowLeft, ExternalLink } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { label, useNetworkMeta } from '../utils/network'
import ErrorBox from '../components/ErrorBox.vue'
import { intlLocale } from '../i18n'

/** 3D-Ansicht eines Raums oder Racks: Racks, Geräte, Kabel, Gewicht/Traglast, Leistung je Phase (#74) */
const props = defineProps({ id: { type: String, required: true } })
const meta = useNetworkMeta()

const canvas = ref(null)
const data = ref(null)
const error = ref('')
const hover = ref(null) // { x, y, info }
const selected = ref(null)
const options = reactive({ media: { copper: true, fiber: true, power: true }, planned: true, colorBy: 'type' })
let engine = null
const colors = ref({})

async function load() {
  error.value = ''
  try {
    data.value = (await api.get(`/api/v1/locations/${props.id}/scene`)).data.data
    if (!engine) {
      // Three.js nur auf dieser Seite laden
      const mod = await import('../utils/scene3d.js')
      colors.value = { type: mod.TYPE_COLORS, medium: mod.MEDIUM_COLORS, phase: mod.PHASE_COLORS }
      engine = new mod.Scene3D(canvas.value)
      window.__portflowScene = engine // für Tests und Fehlersuche
    }
    engine.setOptions(options)
    engine.load(data.value)
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)
onBeforeUnmount(() => {
  engine?.destroy()
  engine = null
  delete window.__portflowScene
})
watch(() => props.id, load)
watch(options, () => engine?.setOptions(options), { deep: true })

function onMove(event) {
  const info = engine?.pick(event)
  const rect = canvas.value.getBoundingClientRect()
  hover.value = info ? { x: event.clientX - rect.left + 14, y: event.clientY - rect.top + 14, info } : null
  canvas.value.style.cursor = info?.kind === 'device' ? 'pointer' : ''
}
function onClick(event) {
  const info = engine?.pick(event)
  selected.value = info?.kind === 'device' ? { device: info.device, rack: info.rack } : null
  engine?.highlight(selected.value?.device.id)
}

const PHASES = ['L1', 'L2', 'L3', 'unknown']
const totals = computed(() => {
  const racks = data.value?.racks || []
  const byPhase = Object.fromEntries(PHASES.map((p) => [p, racks.reduce((s, r) => s + (r.power_by_phase?.[p] || 0), 0)]))
  return { power: racks.reduce((s, r) => s + r.power_w, 0), weight: racks.reduce((s, r) => s + r.load_kg, 0), byPhase, devices: racks.reduce((s, r) => s + r.devices.length, 0) }
})
const cableCounts = computed(() => {
  const counts = { copper: 0, fiber: 0, power: 0 }
  for (const c of data.value?.cables || []) counts[c.medium] = (counts[c.medium] || 0) + 1
  return counts
})
const autoPlaced = computed(() => (data.value?.racks || []).filter((r) => r.auto_position).length)
const kg = (v) => `${Number(v || 0).toLocaleString(intlLocale(), { maximumFractionDigits: 1 })} kg`
const watt = (v) => `${Number(v || 0).toLocaleString(intlLocale())} W`
const MEDIA = { copper: t('Kupfer'), fiber: t('Glasfaser'), power: t('Strom') }
const PHASE_LABELS = { L1: 'L1', L2: 'L2', L3: 'L3', unknown: t('ohne Phase') }
const phaseBar = (rack, p) => (rack.power_w ? `${Math.round(((rack.power_by_phase[p] || 0) / rack.power_w) * 100)}%` : '0%')
</script>

<template>
  <div class="space-y-3">
    <RouterLink v-if="data" :to="{ name: 'customer-locations', params: { id: data.location.customer_id } }" class="inline-flex items-center gap-1 text-sm text-gray-400 hover:text-white">
      <ArrowLeft class="h-4 w-4" /> {{ $t('Orte') }}
    </RouterLink>
    <div class="flex flex-wrap items-baseline justify-between gap-2">
      <h1 class="text-2xl font-semibold">3D: {{ data?.location.path || '…' }}</h1>
      <div v-if="data" class="text-sm text-gray-400">
        {{ $t('{length} Racks · {devices} Geräte · {p2} · {p3}', { length: data.racks.length, devices: totals.devices, p2: kg(totals.weight), p3: watt(totals.power) }) }}
      </div>
    </div>
    <ErrorBox :message="error" />
    <p v-if="autoPlaced" class="text-sm text-amber-400">
      {{ $t('{autoPlaced} Rack(s) ohne Lage im Raum stehen automatisch in einer Reihe. Lage, Maße und Drehung lassen sich unter', { autoPlaced }) }} <em>{{ $t('Orte') }}</em> {{ $t('beim Rack eintragen.') }}
    </p>

    <div class="flex flex-col gap-3 xl:flex-row">
      <div class="relative h-[70vh] min-h-96 flex-1 overflow-hidden rounded-lg border border-gray-800">
        <div ref="canvas" class="absolute inset-0" data-testid="scene" @pointermove="onMove" @pointerleave="hover = null" @click="onClick" />
        <!-- Kamera -->
        <div class="absolute left-3 top-3 flex overflow-hidden rounded border border-gray-700 bg-gray-950/80 text-xs">
          <button v-for="[key, text] in [['iso', $t('Iso')], ['front', $t('Front')], ['side', $t('Seite')], ['top', $t('Oben')]]" :key="key" class="px-2.5 py-1 text-gray-300 hover:bg-gray-800" @click="engine?.setCamera(key)">{{ text }}</button>
        </div>
        <div v-if="data?.racks.length > 1" class="absolute bottom-3 left-3 flex max-w-[70%] flex-wrap gap-1 text-xs">
          <button v-for="r in data.racks" :key="r.id" class="rounded border border-gray-700 bg-gray-950/80 px-2 py-1 text-gray-300 hover:bg-gray-800" @click="engine?.setCamera('front', r.id)">{{ r.name }}</button>
        </div>
        <!-- Tooltip -->
        <div v-if="hover" class="pointer-events-none absolute z-10 max-w-xs rounded border border-gray-700 bg-gray-950/95 px-3 py-2 text-xs text-gray-200 shadow-lg" :style="{ left: `${hover.x}px`, top: `${hover.y}px` }">
          <template v-if="hover.info.kind === 'device'">
            <div class="font-semibold">{{ hover.info.device.name }}</div>
            <div class="text-gray-400">{{ label(meta?.device_types, hover.info.device.type) }}<template v-if="hover.info.device.model"> · {{ hover.info.device.model }}</template></div>
            <div>{{ $t('HE {rack_position}', { rack_position: hover.info.device.rack_position }) }}<template v-if="hover.info.device.rack_units > 1">–{{ hover.info.device.rack_position + hover.info.device.rack_units - 1 }}</template> · {{ hover.info.rack.name }}</div>
            <div v-if="hover.info.device.weight_kg || hover.info.device.power_w">
              <template v-if="hover.info.device.weight_kg">{{ kg(hover.info.device.weight_kg) }}</template><template v-if="hover.info.device.weight_kg && hover.info.device.power_w"> · </template><template v-if="hover.info.device.power_w">{{ watt(hover.info.device.power_w) }}</template><template v-if="hover.info.device.phases?.length"> · {{ hover.info.device.phases.join('+') }}</template>
            </div>
          </template>
          <template v-else>
            <div class="font-semibold">{{ hover.info.cable.name || MEDIA[hover.info.cable.medium] }}<template v-if="hover.info.cable.cable_type"> · {{ hover.info.cable.cable_type }}</template></div>
            <div v-for="end in [hover.info.cable.a, hover.info.cable.b]" :key="end?.port_id">
              <template v-if="end">{{ end.device }} · {{ end.port }}<span v-if="end.outside" class="text-gray-400"> ({{ end.outside }})</span></template>
              <template v-else>{{ $t('offenes Kabelende') }}</template>
            </div>
            <div v-if="hover.info.cable.planned" class="text-amber-400">{{ $t('nur geplant (Soll)') }}</div>
            <div v-if="hover.info.cable.drift" class="text-fuchsia-400">{{ $t('Ist weicht vom Soll ab') }}</div>
          </template>
        </div>
      </div>

      <aside class="space-y-3 xl:w-80">
        <div class="card space-y-3 text-sm">
          <div>
            <label class="label">{{ $t('Färbung') }}</label>
            <select v-model="options.colorBy" class="input" data-testid="color-by">
              <option value="type">{{ $t('Gerätetyp') }}</option>
              <option value="weight">{{ $t('Gewicht und Traglast') }}</option>
              <option value="power">{{ $t('Strom: Phase und Leistung') }}</option>
            </select>
          </div>
          <div>
            <div class="label">{{ $t('Kabel') }}</div>
            <div class="flex flex-wrap gap-x-4 gap-y-1">
              <label v-for="(text, key) in MEDIA" :key="key" class="flex items-center gap-1.5">
                <input v-model="options.media[key]" type="checkbox" />
                <span class="inline-block h-2.5 w-2.5 rounded-full" :style="{ background: colors.medium?.[key] }" />{{ text }} ({{ cableCounts[key] }})
              </label>
              <label class="flex items-center gap-1.5"><input v-model="options.planned" type="checkbox" /> {{ $t('geplante') }}</label>
            </div>
          </div>
          <div class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-400">
            <template v-if="options.colorBy === 'type'">
              <span v-for="(c, t) in colors.type" :key="t" class="flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 rounded-sm" :style="{ background: c }" />{{ label(meta?.device_types, t) }}</span>
            </template>
            <template v-else-if="options.colorBy === 'power'">
              <span v-for="(c, p) in colors.phase" :key="p" class="flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 rounded-sm" :style="{ background: c }" />{{ { multi: $t('mehrere (redundant)'), none: $t('ohne Phase') }[p] || p }}</span>
            </template>
            <template v-else>
              <span>{{ $t('Geräte grün → rot nach Gewicht; Rackwände nach Anteil an der Traglast') }}</span>
            </template>
            <span class="flex items-center gap-1"><span class="inline-block h-2.5 w-2.5 rounded-full bg-fuchsia-400" />{{ $t('Kabel Ist ≠ Soll') }}</span>
          </div>
        </div>

        <div v-if="selected" class="card space-y-1 text-sm" data-testid="selected-device">
          <div class="flex items-start justify-between gap-2">
            <div class="font-semibold">{{ selected.device.name }}</div>
            <RouterLink :to="{ name: 'device', params: { id: selected.device.id } }" class="flex items-center gap-1 text-blue-400 hover:text-blue-300">{{ $t('Öffnen') }} <ExternalLink class="h-3.5 w-3.5" /></RouterLink>
          </div>
          <div class="text-gray-400">{{ label(meta?.device_types, selected.device.type) }}<template v-if="selected.device.model"> · {{ selected.device.model }}</template></div>
          <div class="text-gray-400">{{ $t('{name} · HE {rack_position} · {ports_count} Ports', { name: selected.rack.name, rack_position: selected.device.rack_position, ports_count: selected.device.ports_count }) }}</div>
          <div class="text-gray-400">{{ selected.device.weight_kg ? kg(selected.device.weight_kg) : $t('Gewicht fehlt') }} · {{ selected.device.power_w ? watt(selected.device.power_w) : $t('Leistung fehlt') }}<template v-if="selected.device.phases?.length"> · {{ selected.device.phases.join('+') }}</template></div>
        </div>

        <div v-for="r in data?.racks || []" :key="r.id" class="card space-y-1.5 text-sm" :data-rack="r.name">
          <div class="flex items-baseline justify-between">
            <button class="font-semibold hover:text-blue-400" @click="engine?.setCamera('front', r.id)">{{ r.name }}</button>
            <span class="text-xs text-gray-500">{{ $t('{units} HE · {width_cm}×{depth_cm} cm', { units: r.units, width_cm: r.width_cm, depth_cm: r.depth_cm }) }}</span>
          </div>
          <div class="flex justify-between text-xs text-gray-400">
            <span>{{ $t('Gewicht') }}</span>
            <span :class="r.max_load_kg && r.load_kg > r.max_load_kg ? 'text-red-400' : ''">{{ kg(r.load_kg) }}<template v-if="r.max_load_kg"> / {{ kg(r.max_load_kg) }}</template></span>
          </div>
          <div v-if="r.max_load_kg" class="h-1.5 overflow-hidden rounded bg-gray-800">
            <div class="h-full" :class="r.load_kg > r.max_load_kg ? 'bg-red-500' : r.load_kg > r.max_load_kg * 0.8 ? 'bg-amber-500' : 'bg-green-500'" :style="{ width: `${Math.min(100, (r.load_kg / r.max_load_kg) * 100)}%` }" />
          </div>
          <div class="flex justify-between text-xs text-gray-400"><span>{{ $t('Leistung') }}</span><span>{{ watt(r.power_w) }}</span></div>
          <div v-if="r.power_w" class="flex h-1.5 overflow-hidden rounded bg-gray-800" :title="PHASES.map((p) => `${PHASE_LABELS[p]}: ${watt(r.power_by_phase[p])}`).join(' · ')">
            <div v-for="p in PHASES" :key="p" class="h-full" :style="{ width: phaseBar(r, p), background: colors.phase?.[p] || colors.phase?.none }" />
          </div>
          <div v-if="r.power_w" class="flex flex-wrap gap-x-3 text-xs text-gray-500">
            <span v-for="p in PHASES.filter((x) => r.power_by_phase[x])" :key="p">{{ PHASE_LABELS[p] }} {{ watt(r.power_by_phase[p]) }}</span>
          </div>
          <div v-if="r.unplaced.length" class="text-xs text-gray-500">{{ $t('ohne HE: {p0}', { p0: r.unplaced.map((d) => d.name).join(', ') }) }}</div>
        </div>

        <div v-if="data?.feeds.length" class="card space-y-1 text-sm">
          <div class="label">{{ $t('Einspeisung (USV/PDU)') }}</div>
          <div v-for="f in data.feeds" :key="f.device_id" class="flex justify-between gap-2 text-xs">
            <RouterLink :to="{ name: 'device', params: { id: f.device_id } }" class="truncate hover:text-blue-400">{{ f.name }}<span class="text-gray-500"> · {{ f.phase || $t('Phase?') }}</span></RouterLink>
            <span class="shrink-0 text-gray-400">{{ $t('{p0} · {devices} Geräte', { p0: watt(f.load_w), devices: f.devices }) }}</span>
          </div>
        </div>
      </aside>
    </div>
  </div>
</template>
