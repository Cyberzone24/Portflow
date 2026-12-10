<script setup>
import { computed, ref, watch } from 'vue'
import api, { errorMessage } from '../utils/api'
import { label, useNetworkMeta } from '../utils/network'
import { intlLocale } from '../i18n'
import { t } from '../i18n'

/**
 * 2D-Rack: HE-Belegung von oben (höchste HE) nach unten (HE 1). Mit „units“ wird das Rack zur Auswahl:
 * freie Positionen sind anklickbar, belegte oder zu kleine Lücken werden rot angezeigt (#57).
 */
const props = defineProps({
  rackId: { type: String, required: true },
  units: { type: Number, default: 0 }, // > 0: Auswahlmodus für ein Gerät dieser Höhe
  position: { type: Number, default: null }, // aktuell gewählte unterste HE
  deviceId: { type: String, default: null }, // Gerät, das gerade bearbeitet wird (zählt nicht als belegt)
  deviceName: { type: String, default: '' },
  compact: { type: Boolean, default: false },
})
const emit = defineEmits(['pick', 'loaded'])
const meta = useNetworkMeta()

const rack = ref(null)
const error = ref('')
const hover = ref(null)

async function load() {
  error.value = ''
  try {
    rack.value = (await api.get(`/api/v1/locations/${props.rackId}/rack`)).data.data
    emit('loaded', rack.value)
  } catch (e) {
    rack.value = null
    error.value = errorMessage(e)
  }
}
watch(() => props.rackId, load, { immediate: true })

const others = computed(() => (rack.value?.devices || []).filter((d) => d.id !== props.deviceId))
const height = computed(() => {
  const top = Math.max(0, ...others.value.map((d) => d.rack_position + (d.rack_units || 1) - 1))
  return rack.value?.rack_units || Math.max(42, top)
})
const rows = computed(() => Array.from({ length: height.value }, (_, i) => height.value - i))
const rowOf = (pos, units) => height.value - (pos + units - 1) + 1 // Grid-Zeile der obersten HE

// Belegte HE → Gerät
const occupied = computed(() => {
  const map = {}
  for (const d of others.value) for (let u = d.rack_position; u < d.rack_position + (d.rack_units || 1); u++) map[u] = d
  return map
})

function check(pos, units) {
  if (!pos) return null
  if (pos + units - 1 > height.value) return t('Passt nicht: das Rack hat nur {value} HE.', { value: height.value })
  for (let u = pos; u < pos + units; u++) if (occupied.value[u]) return t('HE {u} belegt durch „{p1}“.', { u, p1: occupied.value[u].name })
  return ''
}
const preview = computed(() => {
  if (!props.units) return null
  const pos = hover.value ?? props.position
  if (!pos) return null
  return { pos, units: props.units, problem: check(pos, props.units), hovering: hover.value !== null }
})
// Wird vom Formular angezeigt (Warnung schon vor dem Speichern)
const positionProblem = computed(() => (props.units && props.position ? check(props.position, props.units) : ''))
defineExpose({ load, positionProblem })

function pick(u) {
  if (!props.units || check(u, props.units)) return
  emit('pick', u)
}

const COLORS = {
  switch: '#1d4ed8', router: '#0369a1', firewall: '#b91c1c', gateway: '#0369a1', access_point: '#0f766e',
  patchpanel: '#374151', server: '#6d28d9', storage: '#7c3aed', pdu: '#b45309', ups: '#a16207',
}
const colorOf = (type) => COLORS[type] || '#475569'
const loadPercent = computed(() => (rack.value?.max_load_kg ? Math.min(100, (rack.value.load_kg / rack.value.max_load_kg) * 100) : 0))
const rowHeight = computed(() => (props.compact ? '1.1rem' : '1.5rem'))
</script>

<template>
  <div class="space-y-2" data-testid="rack">
    <p v-if="error" class="text-sm text-red-400">{{ error }}</p>
    <template v-if="rack">
      <div class="flex flex-wrap items-baseline justify-between gap-x-4 text-xs text-gray-400">
        <span class="font-medium text-gray-300">{{ rack.path }}</span>
        <span>{{ $t('{used_units} / {height} HE belegt', { used_units: rack.used_units, height }) }}<template v-if="rack.load_kg"> {{ $t('· {p0} kg', { p0: rack.load_kg.toLocaleString(intlLocale()) }) }}</template><template v-if="rack.max_load_kg"> {{ $t('von {p0} kg', { p0: rack.max_load_kg.toLocaleString(intlLocale()) }) }}</template></span>
      </div>
      <div v-if="rack.max_load_kg" class="h-1.5 overflow-hidden rounded bg-gray-800">
        <div class="h-full" :class="loadPercent >= 100 ? 'bg-red-500' : loadPercent > 80 ? 'bg-amber-500' : 'bg-green-500'" :style="{ width: `${loadPercent}%` }" />
      </div>

      <div class="flex gap-1 rounded-md border-x-8 border-y-4 border-gray-700 bg-gray-950 p-1" @mouseleave="hover = null">
        <!-- HE-Nummern -->
        <div class="grid w-6 shrink-0 text-right text-[10px] text-gray-500" :style="{ gridTemplateRows: `repeat(${height}, ${rowHeight})` }">
          <span v-for="u in rows" :key="u" class="pr-1 leading-none" :style="{ alignSelf: 'center' }">{{ u }}</span>
        </div>
        <!-- Einbauraum -->
        <div class="relative grid min-w-0 flex-1" :style="{ gridTemplateRows: `repeat(${height}, ${rowHeight})` }">
          <div
            v-for="u in rows"
            :key="'slot' + u"
            class="border-b border-dashed border-gray-800/80"
            :class="units && !occupied[u] ? 'cursor-pointer hover:bg-gray-800/40' : ''"
            :style="{ gridRow: rowOf(u, 1), gridColumn: 1 }"
            :data-unit="u"
            @mouseenter="units ? (hover = u) : null"
            @click="pick(u)"
          />
          <component
            :is="units ? 'div' : 'RouterLink'"
            v-for="d in others"
            :key="d.id"
            :to="units ? undefined : { name: 'device', params: { id: d.id } }"
            class="z-10 m-px flex min-w-0 items-center gap-2 overflow-hidden rounded-sm px-2 text-xs text-white shadow"
            :class="units ? 'pointer-events-none opacity-80' : 'hover:brightness-125'"
            :style="{ gridRow: `${rowOf(d.rack_position, d.rack_units || 1)} / span ${d.rack_units || 1}`, gridColumn: 1, background: colorOf(d.type) }"
            :title="`${d.name} · ${label(meta?.device_types, d.type)}${d.model ? ' · ' + d.model : ''} · ${$t('HE')} ${d.rack_position}${(d.rack_units || 1) > 1 ? '–' + (d.rack_position + d.rack_units - 1) : ''}${d.weight_kg ? ' · ' + d.weight_kg + ' kg' : ''}`"
          >
            <span class="truncate font-medium">{{ d.name }}</span>
            <span v-if="!compact && d.model" class="truncate text-white/60">{{ d.model }}</span>
          </component>
          <div
            v-if="preview"
            class="pointer-events-none z-20 m-px flex items-center overflow-hidden rounded-sm border-2 px-2 text-xs"
            :class="preview.problem ? 'border-red-500 bg-red-500/30 text-red-200' : 'border-blue-400 bg-blue-500/40 text-white'"
            :style="{ gridRow: `${Math.max(1, rowOf(preview.pos, preview.units))} / span ${Math.min(preview.units, height - preview.pos + 1)}`, gridColumn: 1 }"
            data-testid="rack-preview"
          >
            <span class="truncate">{{ $t('{p0} · HE {pos}', { p0: deviceName || $t('Neues Gerät'), pos: preview.pos }) }}<template v-if="preview.units > 1">–{{ preview.pos + preview.units - 1 }}</template></span>
          </div>
        </div>
      </div>
      <p v-if="preview?.problem" class="text-xs text-red-400">{{ preview.problem }}</p>
      <p v-else-if="units" class="text-xs text-gray-500">{{ $t('Freie HE anklicken, um das Gerät ({units} HE) dort einzubauen.', { units }) }}</p>

      <div v-if="rack.unplaced.length" class="text-xs text-gray-400">
        {{ $t('Im Rack ohne HE:') }}
        <template v-for="(d, i) in rack.unplaced" :key="d.id"><template v-if="i">, </template><RouterLink :to="{ name: 'device', params: { id: d.id } }" class="hover:text-blue-400">{{ d.name }}</RouterLink></template>
      </div>
    </template>
  </div>
</template>
