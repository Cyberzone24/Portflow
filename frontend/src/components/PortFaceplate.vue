<script setup>
import { computed, ref, watch } from 'vue'
import { Zap } from '@lucide/vue'
import { formatVlans, untaggedVlan, useNetworkMeta, useVlanDirectory, vlanColor } from '../utils/network'
import { t } from '../i18n'

/**
 * Frontansicht eines Geräts: Ports wie auf der Frontblende (ungerade oben, gerade unten),
 * gruppiert nach Stack-Einheit und Medium. Färbung nach Status, VLAN oder Kabel (#26).
 */
const props = defineProps({
  ports: { type: Array, required: true },
  customerId: { type: String, required: true },
  selected: { type: String, default: null },
  passive: { type: Boolean, default: false }, // Patchpanel, Dose: kein Link-Status, nur Kabel und VLAN
})
const emit = defineEmits(['select'])
const meta = useNetworkMeta()
const vlans = useVlanDirectory(props.customerId)

const MODES = computed(() => (props.passive ? { cable: t('Kabel'), vlan: 'VLAN' } : { status: t('Status'), vlan: 'VLAN', cable: t('Kabel') }))
const stored = localStorage.getItem('portflow.faceplate') || 'status'
const mode = ref(MODES.value[stored] ? stored : Object.keys(MODES.value)[0])
watch(mode, (m) => localStorage.setItem('portflow.faceplate', m))

const MEDIA_ORDER = ['copper', 'fiber', 'power', 'other']
function medium(type) {
  for (const [key, types] of Object.entries(meta.value?.port_media || {})) if (types.includes(type)) return key
  return 'other'
}
// Stack-Einheit aus Namen wie „GE1/0/12“ (erste Zahl vor „/x/y“)
const unitOf = (name) => name.match(/(\d+)\/\d+\/\d+/)?.[1] || ''
const shortName = (name) => name.match(/(\d+)\s*$/)?.[1] || name.slice(0, 4)

const groups = computed(() => {
  const map = new Map()
  for (const port of props.ports) {
    const key = `${unitOf(port.name)}|${medium(port.type)}`
    if (!map.has(key)) map.set(key, { unit: unitOf(port.name), medium: medium(port.type), ports: [] })
    map.get(key).ports.push(port)
  }
  const list = [...map.values()].sort((a, b) => a.unit.localeCompare(b.unit, undefined, { numeric: true }) || MEDIA_ORDER.indexOf(a.medium) - MEDIA_ORDER.indexOf(b.medium))
  // Mehr als 8 Ports: zweireihig wie auf der Blende (1 3 5 … oben, 2 4 6 … unten)
  return list.map((g) => {
    const rows = g.ports.length > 8 ? 2 : 1
    const columns = []
    for (let i = 0; i < g.ports.length; i += rows) columns.push(g.ports.slice(i, i + rows))
    return { ...g, columns }
  })
})
const units = computed(() => [...new Set(groups.value.map((g) => g.unit))])

// --- Färbung
const STATUS = {
  up: { color: '#22c55e', label: t('Link') },
  down: { color: '#7f1d1d', label: t('kein Link') },
  admin_down: { color: '#4b5563', label: t('abgeschaltet') },
  inactive: { color: 'transparent', label: t('deaktiviert (Doku)') },
  unknown: { color: 'transparent', label: t('nie beobachtet') },
}
const CABLE = {
  both: { color: '#22c55e', label: t('gesteckt wie geplant') },
  actual: { color: '#3b82f6', label: t('gesteckt, ohne Soll') },
  expected: { color: '#f59e0b', label: t('geplant, nicht gesteckt') },
  none: { color: 'transparent', label: t('frei') },
}

function statusOf(port) {
  if (port.status !== 'active') return 'inactive'
  if (port.observed.admin_status === 'down') return 'admin_down'
  return { up: 'up', down: 'down' }[port.observed.oper_status] || 'unknown'
}
function cableOf(port) {
  const links = port.links || []
  if (links.some((l) => l.actual && l.expected)) return 'both'
  if (links.some((l) => l.actual)) return 'actual'
  if (links.some((l) => l.expected)) return 'expected'
  return 'none'
}
function vlanOf(port) {
  const u = untaggedVlan(port)
  if (u !== null) return { key: u, color: vlanColor(u, vlans.value) }
  const all = port.observed.vlans?.length ? port.observed.vlans : port.expected.vlans || []
  return all.length ? { key: 'trunk', color: null } : { key: 'none', color: 'transparent' }
}
// Soll- und Ist-Untagged-VLAN weichen ab
function vlanDrift(port) {
  const exp = port.expected.vlans || []
  const obs = port.observed.vlans || []
  return exp.length && obs.length && formatVlans(exp) !== formatVlans(obs)
}

function fill(port) {
  if (mode.value === 'status') return STATUS[statusOf(port)].color
  if (mode.value === 'cable') return CABLE[cableOf(port)].color
  return vlanOf(port).color
}
function style(port) {
  const color = fill(port)
  if (color === null) return { background: 'repeating-linear-gradient(135deg, #64748b 0 3px, #334155 3px 6px)' }
  return { background: color }
}
// In der Doku deaktivierte Ports gestrichelt, egal in welcher Färbung
const dashed = (port) => port.status !== 'active'

function title(port) {
  const lines = [port.name]
  if (port.observed.name && port.observed.name !== port.name) lines.push(t('Gerät: {name}', { name: port.observed.name }))
  lines.push(t('Status: {p0}{p1}', { p0: STATUS[statusOf(port)].label, p1: port.observed.speed ? ` · ${port.observed.speed} Mbit/s` : '' }))
  const exp = formatVlans(port.expected.vlans)
  const obs = formatVlans(port.observed.vlans)
  lines.push(t('VLANs Soll {exp} / Ist {obs}', { exp, obs }))
  for (const l of port.links || []) {
    const kind = l.actual && l.expected ? '' : ' ' + (l.actual ? t('(Ist)') : t('(Soll)'))
    lines.push(`→ ${l.peer ? `${l.peer.device_name} · ${l.peer.port_name}` : t('offenes Kabelende')}${kind}`)
  }
  if (port.observed.poe_power_w) lines.push(t('PoE {poe_power_w} W', { poe_power_w: port.observed.poe_power_w }))
  if (port.description) lines.push(port.description)
  return lines.join('\n')
}

const legend = computed(() => {
  if (mode.value === 'status') return countBy(statusOf, STATUS)
  if (mode.value === 'cable') return countBy(cableOf, CABLE)
  const counts = new Map()
  for (const p of props.ports) {
    const v = vlanOf(p)
    counts.set(v.key, (counts.get(v.key) || 0) + 1)
  }
  return [...counts.entries()]
    .sort(([a], [b]) => (typeof a === 'number' ? a : 1e5) - (typeof b === 'number' ? b : 1e5))
    .map(([key, count]) => ({
      key,
      count,
      color: key === 'trunk' ? null : key === 'none' ? 'transparent' : vlanColor(key, vlans.value),
      label: key === 'trunk' ? t('nur tagged (Trunk)') : key === 'none' ? t('ohne VLAN') : t('VLAN {key}{p1}', { key, p1: vlans.value[key]?.name ? ` · ${vlans.value[key].name}` : '' }),
    }))
})
function countBy(fn, dict) {
  const counts = {}
  for (const p of props.ports) counts[fn(p)] = (counts[fn(p)] || 0) + 1
  return Object.entries(dict)
    .filter(([k]) => counts[k])
    .map(([key, d]) => ({ key, count: counts[key], color: d.color, label: d.label }))
}
const swatch = (color) => (color === null ? { background: 'repeating-linear-gradient(135deg, #64748b 0 3px, #334155 3px 6px)' } : { background: color })

const SIZE = { copper: 'h-6 w-7', fiber: 'h-5 w-8', power: 'h-7 w-7 rounded-full', other: 'h-6 w-7' }
</script>

<template>
  <section class="space-y-2" data-testid="faceplate">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="text-lg font-semibold">{{ $t('Frontansicht') }}</h2>
      <div class="flex overflow-hidden rounded border border-gray-700 text-sm">
        <button
          v-for="(text, key) in MODES"
          :key="key"
          class="px-3 py-1"
          :class="mode === key ? 'bg-blue-600 text-white' : 'text-gray-400 hover:bg-gray-800'"
          @click="mode = key"
        >
          {{ text }}
        </button>
      </div>
    </div>
    <div class="card space-y-3 overflow-x-auto">
      <div v-for="unit in units" :key="unit" class="flex items-end gap-5 rounded-md border border-gray-700 bg-gray-950 px-4 py-3">
        <div v-if="units.length > 1" class="self-center text-xs font-semibold text-gray-500">#{{ unit }}</div>
        <div v-for="g in groups.filter((x) => x.unit === unit)" :key="g.medium" class="flex gap-1">
          <div v-for="(column, ci) in g.columns" :key="ci" class="flex flex-col gap-1" :class="ci > 0 && ci % 6 === 0 ? 'ml-2' : ''">
            <button
              v-for="(port, ri) in column"
              :key="port.id"
              type="button"
              class="relative flex flex-col items-center"
              :class="ri === 1 ? 'flex-col-reverse' : ''"
              :title="title(port)"
              :data-port="port.name"
              @click="emit('select', port)"
            >
              <span class="text-[10px] leading-3 text-gray-500">{{ shortName(port.name) }}</span>
              <span
                class="relative block rounded-sm border"
                :class="[SIZE[g.medium], selected === port.id ? 'border-white ring-2 ring-blue-400' : 'border-gray-600', dashed(port) ? 'border-dashed' : '']"
                :style="style(port)"
              >
                <span v-if="g.medium === 'copper'" class="absolute inset-x-2 top-0 h-1 rounded-b-sm bg-gray-950/70" />
                <Zap v-if="port.poe" class="absolute -right-1 -top-1 h-3 w-3" :class="port.observed.poe_power_w ? 'fill-amber-400 text-amber-400' : 'text-amber-600'" />
                <span v-if="mode === 'vlan' && vlanDrift(port)" class="absolute -bottom-1 -right-1 h-2 w-2 rounded-full bg-red-500 ring-1 ring-gray-950" />
              </span>
            </button>
          </div>
        </div>
      </div>
      <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-400">
        <span v-for="l in legend" :key="l.key" class="flex items-center gap-1.5">
          <span class="inline-block h-3 w-3 rounded-sm border border-gray-600" :style="swatch(l.color)" />{{ l.label }} ({{ l.count }})
        </span>
        <span v-if="mode === 'vlan' && ports.some(vlanDrift)" class="flex items-center gap-1.5"><span class="inline-block h-2 w-2 rounded-full bg-red-500" />{{ $t('Soll ≠ Ist') }}</span>
        <span v-if="ports.some((p) => p.poe)" class="flex items-center gap-1.5"><Zap class="h-3 w-3 fill-amber-400 text-amber-400" />{{ $t('PoE aktiv') }}</span>
      </div>
    </div>
  </section>
</template>
