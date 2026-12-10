<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { Download, Maximize, Minus, Monitor, Network, Plus, Radio, Router as RouterIcon, Server, Shield, HelpCircle, X } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { formatDate } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const router = useRouter()

// --- Einstellungen (bleiben im Browser gespeichert)
const LAYERS = [
  ['state', t('Soll/Ist-Status')], ['ports', t('Portnamen')], ['medium', t('Medium/Kabel')], ['speed', t('Geschwindigkeit')], ['vlans', 'VLANs'],
  ['path', t('Patchweg')], ['ip', t('IP-Adressen')], ['model', t('Modell')], ['location', t('Standort')], ['endpoints', t('Endgeräte')], ['unknown', t('Unbekannte Nachbarn')],
]
const STORAGE = 'portflow.topology'
const saved = JSON.parse(localStorage.getItem(STORAGE) || '{}')
const show = reactive({ state: true, ports: false, medium: true, speed: false, vlans: false, path: false, ip: true, model: false, location: false, endpoints: false, unknown: false, ...(saved.show || {}) })
const mode = ref(saved.mode || 'tree')
const problemsOnly = ref(false)
watch([show, mode], () => localStorage.setItem(STORAGE, JSON.stringify({ show: { ...show }, mode: mode.value })), { deep: true })

const data = ref(null)
const sites = ref([])
const siteId = ref('')
const error = ref('')
const loading = ref(false)
const search = ref('')
const hover = ref(null) // { type: 'node'|'link', id }
const selected = ref(null)

async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data: res } = await api.get(`/api/v1/customers/${props.id}/topology`, {
      params: { site_id: siteId.value || undefined, endpoints: show.endpoints ? 1 : undefined, unknown: show.unknown ? 1 : undefined },
    })
    data.value = res.data
    sites.value = res.sites
    selected.value = null
    requestAnimationFrame(fit)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch([siteId, () => show.endpoints, () => show.unknown], load)

// --- Raster
const COL_W = 190
const NODE_W = 160
const LEFT = 150
const nodeLines = computed(() => 2 + (show.ip ? 1 : 0) + (show.location ? 1 : 0))
const NODE_H = computed(() => 14 + 14 * nodeLines.value)
const infoLines = computed(() => (show.speed || show.medium ? 1 : 0) + (show.vlans ? 1 : 0) + (show.path ? 1 : 0))
const ROW_GAP = computed(() => 56 + 22 * infoLines.value + (show.ports ? 14 : 0))
const ROW_H = computed(() => NODE_H.value + ROW_GAP.value)
const TOP = computed(() => (mode.value === 'location' ? 64 : 28))

const nodes = computed(() => data.value?.nodes || [])
const byId = computed(() => Object.fromEntries(nodes.value.map((n) => [n.id, n])))
const gridOf = (n) => (mode.value === 'location' ? n.location_grid : n.grid)
function pos(n) {
  const g = gridOf(n)
  return { x: LEFT + g.x * COL_W + (COL_W - NODE_W) / 2, y: TOP.value + g.y * ROW_H.value }
}
const size = computed(() => {
  const s = mode.value === 'location' ? data.value?.location_size : data.value?.size
  return { w: LEFT + (s?.columns || 1) * COL_W + 40, h: TOP.value + (s?.rows || 1) * ROW_H.value }
})

// --- Kanten: orthogonal, Kinder einer Zeile tiefer über eine gemeinsame Sammelleitung, längere Wege in der Spaltenlücke
const STATE = {
  ok: ['#22c55e', t('dokumentiert und gemeldet'), null],
  documented: ['#94a3b8', t('nur dokumentiert (kein LLDP)'), null],
  observed: ['#f59e0b', t('gemeldet, nicht dokumentiert'), '6 4'],
  mismatch: ['#ef4444', t('dokumentiert, aber anderes Gegenüber gemeldet'), '6 4'],
}
const width = (l) => (!show.speed || !l.speed ? 2 : l.speed >= 25000 ? 5 : l.speed >= 10000 ? 4 : l.speed >= 1000 ? 2.5 : 1.5)
const speedText = (s) => (!s ? '' : s >= 1000 ? `${s / 1000}G` : `${s}M`)
function ranges(list) {
  const out = []
  for (const v of [...list].sort((a, b) => a - b)) {
    const last = out.at(-1)
    if (last && v === last[1] + 1) last[1] = v
    else out.push([v, v])
  }
  return out.map(([a, b]) => (a === b ? `${a}` : `${a}-${b}`)).join(',')
}
const vlanText = (p) => {
  if (!p?.vlans) return ''
  const parts = []
  if (p.vlans.untagged.length) parts.push(`U${ranges(p.vlans.untagged)}`)
  if (p.vlans.tagged.length) parts.push(`T${ranges(p.vlans.tagged)}`)
  return parts.join(' ')
}
const short = (s, n = 28) => (s && s.length > n ? `${s.slice(0, n - 1)}…` : s || '')

const links = computed(() => {
  if (!data.value) return []
  const groups = {}
  for (const l of data.value.links) {
    if (!byId.value[l.a.device_id] || !byId.value[l.b.device_id]) continue
    const key = [l.a.device_id, l.b.device_id].sort().join('|')
    ;(groups[key] ||= []).push(l)
  }
  const out = []
  for (const list of Object.values(groups)) {
    list.forEach((l, i) => out.push(route(l, i, list.length)))
  }
  return out
})

function route(l, i, n) {
  const A = pos(byId.value[l.a.device_id])
  const B = pos(byId.value[l.b.device_id])
  const up = A.y < B.y || (A.y === B.y && A.x <= B.x)
  const [s, t, sEnd, tEnd] = up ? [A, B, l.a, l.b] : [B, A, l.b, l.a]
  const off = (i - (n - 1) / 2) * 7
  const sx = s.x + NODE_W / 2 + off
  const tx = t.x + NODE_W / 2 + off
  const sb = s.y + NODE_H.value
  const tt = t.y
  const info = [
    [show.speed ? speedText(l.speed) : '', show.medium ? ({ fiber: t('LWL'), copper: t('Kupfer') }[l.medium] || '') : '', show.medium && l.cable_types.length ? l.cable_types.join('/') : '', show.medium && l.planned ? t('geplant') : '']
      .filter(Boolean).join(' · '),
    show.vlans ? short(vlanText(tEnd.port) || vlanText(sEnd.port)) : '',
    show.path && l.path.length ? short(t('über {p0}', { p0: l.path.join(' → ') }), 34) : '',
  ].filter(Boolean)
  let d
  let bus
  if (s.y === t.y) {
    const y = sb + 16 + Math.abs(off)
    d = `M${sx},${sb} V${y} H${tx} V${sb}`
    bus = y
    return { l, d, sPort: { x: sx + 4, y: sb + 12 }, tPort: { x: tx + 4, y: sb + 12 }, info: { x: (sx + tx) / 2, y: y + 12, anchor: 'middle' }, lines: info, sEnd, tEnd, bus }
  }
  const rows = Math.round((t.y - s.y) / ROW_H.value)
  // Parallele Kanten (LAG, Soll neben Ist) bekommen eine eigene Sammelleitung
  bus = sb + 18 + i * 6
  if (rows === 1) {
    d = `M${sx},${sb} V${bus} H${tx} V${tt}`
  } else {
    // Spaltenlücke links neben der Zielspalte, Einstieg kurz über der Zielzeile
    const gx = t.x - (COL_W - NODE_W) / 2 + off / 2
    const enter = tt - ROW_GAP.value + 26 + i * 6
    d = `M${sx},${sb} V${bus} H${gx} V${enter} H${tx} V${tt}`
  }
  // Beschriftung: Portnamen je Kante gestapelt, Zusatzinfos nur einmal je Gerätepaar
  const base = sb + 18 + (n - 1) * 6
  return {
    l, d, sEnd, tEnd, bus,
    sPort: { x: tx + 5 + i * 0, y: base + 13 + i * 11 }, tPort: { x: tx + 5, y: tt - 5 - (n - 1 - i) * 11 },
    info: { x: tx + 5, y: base + 13 + (show.ports ? n * 11 : 0), anchor: 'start' }, lines: i === 0 ? info : [],
  }
}

// --- Hervorhebung
const matches = computed(() => {
  const q = search.value.trim().toLowerCase()
  return q ? new Set(nodes.value.filter((n) => `${n.name} ${n.mgmt_ip || ''} ${n.model || ''}`.toLowerCase().includes(q)).map((n) => n.id)) : null
})
const focusIds = computed(() => {
  const h = hover.value || selected.value
  if (!h) return null
  if (h.type === 'link') {
    const l = data.value.links.find((x) => x.id === h.id)
    return l ? { links: new Set([l.id]), nodes: new Set([l.a.device_id, l.b.device_id]) } : null
  }
  const ls = data.value.links.filter((x) => x.a.device_id === h.id || x.b.device_id === h.id)
  return { links: new Set(ls.map((x) => x.id)), nodes: new Set([h.id, ...ls.flatMap((x) => [x.a.device_id, x.b.device_id])]) }
})
const linkOpacity = (l) => {
  if (problemsOnly.value && ['ok', 'documented'].includes(l.state)) return 0.15
  if (focusIds.value && !focusIds.value.links.has(l.id)) return 0.15
  return 1
}
const nodeOpacity = (n) => {
  if (matches.value && !matches.value.has(n.id)) return 0.3
  if (focusIds.value && !focusIds.value.nodes.has(n.id)) return 0.35
  return n.outside_site ? 0.6 : 1
}

// --- Knotenstil
const NODE_STYLE = {
  router: ['#818cf8', RouterIcon], gateway: ['#818cf8', RouterIcon], firewall: ['#f472b6', Shield],
  switch: ['#60a5fa', Network], access_point: ['#2dd4bf', Radio], unknown: ['#f59e0b', HelpCircle],
}
const styleOf = (n) => NODE_STYLE[n.type] || (n.kind === 'endpoint' ? ['#9ca3af', ['server', 'storage'].includes(n.type) ? Server : Monitor] : ['#9ca3af', Monitor])
function nodeText(n) {
  return [
    show.model && (n.model || n.manufacturer) ? short([n.manufacturer, n.model].filter(Boolean).join(' '), 24) : n.type_label,
    show.ip ? n.mgmt_ip || '–' : null,
    show.location ? short(n.location || t('ohne Ort'), 24) : null,
  ].filter((x) => x !== null)
}

// --- Zoom und Verschieben
const view = reactive({ x: 0, y: 0, k: 1 })
const box = ref(null)
const svg = ref(null)
let drag = null
function fit() {
  if (!box.value) return
  const r = box.value.getBoundingClientRect()
  const k = Math.min(1.2, Math.max(0.2, Math.min(r.width / size.value.w, r.height / size.value.h)))
  Object.assign(view, { k, x: (r.width - size.value.w * k) / 2, y: 10 })
}
function zoom(factor, cx = null, cy = null) {
  const r = box.value.getBoundingClientRect()
  const px = cx ?? r.width / 2
  const py = cy ?? r.height / 2
  const k = Math.min(3, Math.max(0.15, view.k * factor))
  view.x = px - ((px - view.x) * k) / view.k
  view.y = py - ((py - view.y) * k) / view.k
  view.k = k
}
function onWheel(e) {
  const r = box.value.getBoundingClientRect()
  zoom(e.deltaY < 0 ? 1.1 : 1 / 1.1, e.clientX - r.left, e.clientY - r.top)
}
function onDown(e) {
  if (e.button !== 0) return
  drag = { x: e.clientX, y: e.clientY, vx: view.x, vy: view.y, moved: false }
}
function onMove(e) {
  if (!drag) return
  const dx = e.clientX - drag.x
  const dy = e.clientY - drag.y
  if (Math.abs(dx) + Math.abs(dy) > 3) drag.moved = true
  view.x = drag.vx + dx
  view.y = drag.vy + dy
}
function onUp() {
  if (drag && !drag.moved) selected.value = null
  drag = null
}
function pick(type, id, e) {
  e.stopPropagation()
  selected.value = { type, id }
}
function centerOn() {
  const id = matches.value && [...matches.value][0]
  if (!id) return
  const p = pos(byId.value[id])
  const r = box.value.getBoundingClientRect()
  view.k = Math.max(view.k, 0.9)
  view.x = r.width / 2 - (p.x + NODE_W / 2) * view.k
  view.y = r.height / 2 - (p.y + NODE_H.value / 2) * view.k
  selected.value = { type: 'node', id }
}

function exportSvg() {
  const clone = svg.value.cloneNode(true)
  clone.querySelector('[data-viewport]').setAttribute('transform', '')
  clone.setAttribute('viewBox', `0 0 ${size.value.w} ${size.value.h}`)
  clone.setAttribute('width', size.value.w)
  clone.setAttribute('height', size.value.h)
  clone.setAttribute('xmlns', 'http://www.w3.org/2000/svg')
  const blob = new Blob([new XMLSerializer().serializeToString(clone)], { type: 'image/svg+xml' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = `topologie-${new Date().toISOString().slice(0, 10)}.svg`
  a.click()
  URL.revokeObjectURL(a.href)
}

// --- Details
const selectedNode = computed(() => (selected.value?.type === 'node' ? byId.value[selected.value.id] : null))
const selectedLink = computed(() => (selected.value?.type === 'link' ? data.value.links.find((l) => l.id === selected.value.id) : null))
const nodeLinks = computed(() => (selectedNode.value ? data.value.links.filter((l) => l.a.device_id === selectedNode.value.id || l.b.device_id === selectedNode.value.id) : []))
const otherEnd = (l, id) => (l.a.device_id === id ? [l.a, l.b] : [l.b, l.a])
const SOURCE = { snmp: 'SNMP', unifi: 'UniFi', cli: 'CLI', lldp: 'LLDP' }
function openDevice(n) {
  if (n.kind !== 'unknown') router.push({ name: 'device', params: { id: n.id } })
}
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-3">
      <ErrorBox :message="error" />

      <!-- Werkzeugleiste -->
      <div class="card space-y-3 p-3">
        <div class="flex flex-wrap items-center gap-2">
          <select v-model="mode" class="input w-auto text-sm">
            <option value="tree">{{ $t('Raster nach Uplinks') }}</option>
            <option value="location">{{ $t('Raster nach Räumen') }}</option>
          </select>
          <select v-model="siteId" class="input w-auto text-sm">
            <option value="">{{ $t('Alle Standorte') }}</option>
            <option v-for="s in sites" :key="s.id" :value="s.id">{{ s.name }}</option>
          </select>
          <input v-model="search" class="input w-56 text-sm" :placeholder="$t('Gerät suchen (Name, IP)')" @keydown.enter="centerOn" />
          <label class="flex items-center gap-1.5 text-sm text-gray-400"><input v-model="problemsOnly" type="checkbox" /> {{ $t('Abweichungen hervorheben') }}</label>
          <div class="ml-auto flex gap-1">
            <button class="btn-secondary px-2" :title="$t('Verkleinern')" :aria-label="$t('Verkleinern')" @click="zoom(1 / 1.25)"><Minus class="h-4 w-4" /></button>
            <button class="btn-secondary px-2" :title="$t('Vergrößern')" :aria-label="$t('Vergrößern')" @click="zoom(1.25)"><Plus class="h-4 w-4" /></button>
            <button class="btn-secondary px-2" :title="$t('Einpassen')" :aria-label="$t('Einpassen')" @click="fit"><Maximize class="h-4 w-4" /></button>
            <button class="btn-secondary px-2" :title="$t('Als SVG speichern')" :aria-label="$t('Als SVG speichern')" :disabled="!data" @click="exportSvg"><Download class="h-4 w-4" /></button>
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-1.5">
          <span class="mr-1 text-xs uppercase tracking-wide text-gray-500">{{ $t('Ebenen') }}</span>
          <button v-for="[key, label] in LAYERS" :key="key" type="button" class="rounded-full border px-2.5 py-0.5 text-xs"
            :class="show[key] ? 'border-blue-500 bg-blue-500/15 text-white' : 'border-gray-800 text-gray-500 hover:text-gray-300'" @click="show[key] = !show[key]">
            {{ label }}
          </button>
        </div>
        <div v-if="data" class="flex flex-wrap items-center gap-4 text-xs text-gray-400">
          <span v-for="(s, k) in STATE" :key="k" class="flex items-center gap-1.5" :class="{ 'opacity-40': !show.state }">
            <svg width="26" height="8"><line x1="1" y1="4" x2="25" y2="4" :stroke="s[0]" stroke-width="2.5" :stroke-dasharray="s[2]" /></svg>
            {{ s[1] }} ({{ data.counts.states[k] || 0 }})
          </span>
          <span v-if="show.medium" class="flex items-center gap-1.5">
            <svg width="26" height="8"><line x1="1" y1="4" x2="25" y2="4" stroke="#94a3b8" stroke-width="4" /><line x1="1" y1="4" x2="25" y2="4" stroke="#030712" stroke-width="1.5" /></svg> {{ $t('LWL') }}
          </span>
          <span class="ml-auto">{{ $t('{nodes} Geräte · {links} Verbindungen', { nodes: data.counts.nodes, links: data.counts.links }) }}</span>
        </div>
      </div>

      <div class="flex gap-3">
        <!-- Grafik -->
        <div ref="box" class="card relative h-[calc(100vh-300px)] min-h-[480px] flex-1 touch-none overflow-hidden p-0" @wheel.prevent="onWheel" @pointerdown="onDown" @pointermove="onMove" @pointerup="onUp" @pointerleave="drag = null">
          <p v-if="loading" class="absolute left-4 top-3 text-sm text-gray-500">{{ $t('Lade …') }}</p>
          <p v-else-if="data && !nodes.length" class="absolute left-4 top-3 text-sm text-gray-500">{{ $t('Keine aktiven Geräte (Router, Firewalls, Switches, Access Points) dokumentiert.') }}</p>
          <svg ref="svg" class="h-full w-full cursor-grab select-none" font-family="ui-sans-serif, system-ui, sans-serif">
            <rect x="0" y="0" width="100%" height="100%" fill="#030712" />
            <g v-if="data" data-viewport :transform="`translate(${view.x},${view.y}) scale(${view.k})`">
              <!-- Zeilen (Ebenen) -->
              <template v-for="(r, i) in data.rows" :key="`r${r.y}`">
                <rect :x="0" :y="TOP + r.y * ROW_H - ROW_GAP / 2" :width="size.w" :height="ROW_H" :fill="i % 2 ? '#0b1220' : '#060b16'" />
                <text :x="12" :y="TOP + r.y * ROW_H + NODE_H / 2 + 4" fill="#64748b" font-size="12" font-weight="600">{{ r.label }}</text>
              </template>
              <!-- Raumspalten -->
              <template v-if="mode === 'location'">
                <g v-for="g in data.groups" :key="`g${g.id}`">
                  <rect :x="LEFT + g.x * COL_W + 4" :y="8" :width="g.width * COL_W - 8" :height="size.h - 8" rx="10" fill="#1e293b" fill-opacity="0.25" stroke="#334155" stroke-dasharray="4 4" />
                  <text :x="LEFT + g.x * COL_W + 14" :y="30" fill="#cbd5e1" font-size="12" font-weight="600">{{ short(g.label, Math.max(18, g.width * 26)) }}</text>
                </g>
              </template>

              <!-- Kanten -->
              <g v-for="e in links" :key="e.l.id" :opacity="linkOpacity(e.l)" class="cursor-pointer"
                @pointerenter="hover = { type: 'link', id: e.l.id }" @pointerleave="hover = null" @pointerdown.stop @click="pick('link', e.l.id, $event)">
                <path :d="e.d" fill="none" stroke="transparent" stroke-width="12" />
                <path :d="e.d" fill="none" :stroke="show.state ? STATE[e.l.state][0] : '#94a3b8'" :stroke-width="show.medium && e.l.medium === 'fiber' ? width(e.l) + 2.5 : width(e.l)"
                  :stroke-dasharray="show.state ? STATE[e.l.state][2] : null" stroke-linejoin="round" />
                <path v-if="show.medium && e.l.medium === 'fiber'" :d="e.d" fill="none" stroke="#030712" :stroke-width="Math.max(1.2, width(e.l) - 1.5)" stroke-linejoin="round" />
                <template v-if="show.ports">
                  <text v-if="e.sEnd.port" :x="e.sPort.x" :y="e.sPort.y" fill="#94a3b8" font-size="10">↑ {{ short(e.sEnd.port.name, 18) }}</text>
                  <text v-if="e.tEnd.port" :x="e.tPort.x" :y="e.tPort.y" fill="#cbd5e1" font-size="10">{{ short(e.tEnd.port.name, 18) }}</text>
                </template>
                <text v-for="(line, k) in e.lines" :key="k" :x="e.info.x" :y="e.info.y + k * 11" :text-anchor="e.info.anchor" fill="#a5b4fc" font-size="10">{{ line }}</text>
              </g>

              <!-- Knoten -->
              <g v-for="n in nodes" :key="n.id" :transform="`translate(${pos(n).x},${pos(n).y})`" :opacity="nodeOpacity(n)" class="cursor-pointer"
                @pointerenter="hover = { type: 'node', id: n.id }" @pointerleave="hover = null" @pointerdown.stop @click="pick('node', n.id, $event)" @dblclick="openDevice(n)">
                <rect :width="NODE_W" :height="NODE_H" rx="8" :fill="n.kind === 'endpoint' ? '#111827' : '#0f172a'"
                  :stroke="selected?.id === n.id ? '#ffffff' : matches?.has(n.id) ? '#facc15' : styleOf(n)[0]"
                  :stroke-width="selected?.id === n.id || matches?.has(n.id) ? 2.5 : 1.5" :stroke-dasharray="n.kind === 'unknown' || n.outside_site ? '5 3' : null" />
                <rect :width="4" :height="NODE_H - 12" x="0" y="6" rx="2" :fill="styleOf(n)[0]" />
                <component :is="styleOf(n)[1]" :x="10" :y="9" :size="16" :color="styleOf(n)[0]" />
                <text x="32" y="21" fill="#f8fafc" font-size="12.5" font-weight="600">{{ short(n.name, 18) }}</text>
                <text v-for="(t, k) in nodeText(n)" :key="k" x="12" :y="38 + k * 14" fill="#94a3b8" font-size="10.5">{{ t }}</text>
                <g v-if="!show.endpoints && n.endpoints" :transform="`translate(${NODE_W - 34},${NODE_H - 9})`">
                  <rect width="40" height="16" rx="8" fill="#1f2937" stroke="#374151" />
                  <component :is="Monitor" :x="6" :y="3" :size="10" color="#9ca3af" />
                  <text x="19" y="12" fill="#d1d5db" font-size="10">{{ n.endpoints }}</text>
                </g>
              </g>
            </g>
          </svg>
        </div>

        <!-- Details -->
        <aside v-if="selectedNode || selectedLink" class="card w-80 shrink-0 space-y-3 overflow-y-auto text-sm" style="max-height: calc(100vh - 300px)">
          <div class="flex items-start justify-between gap-2">
            <h3 class="font-semibold">{{ selectedNode ? selectedNode.name : $t('Verbindung') }}</h3>
            <button class="text-gray-500 hover:text-white" :title="$t('Schließen')" :aria-label="$t('Schließen')" @click="selected = null"><X class="h-4 w-4" /></button>
          </div>
          <template v-if="selectedNode">
            <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-gray-300">
              <dt class="text-gray-500">{{ $t('Typ') }}</dt><dd>{{ selectedNode.type_label }}</dd>
              <template v-if="selectedNode.model"><dt class="text-gray-500">{{ $t('Modell') }}</dt><dd>{{ [selectedNode.manufacturer, selectedNode.model].filter(Boolean).join(' ') }}</dd></template>
              <template v-if="selectedNode.mgmt_ip"><dt class="text-gray-500">{{ $t('IP') }}</dt><dd class="font-mono">{{ selectedNode.mgmt_ip }}</dd></template>
              <template v-if="selectedNode.location"><dt class="text-gray-500">{{ $t('Ort') }}</dt><dd>{{ selectedNode.location }}</dd></template>
              <template v-if="selectedNode.endpoints"><dt class="text-gray-500">{{ $t('Endgeräte') }}</dt><dd>{{ selectedNode.endpoints }}</dd></template>
              <template v-if="selectedNode.outside_site"><dt class="text-gray-500">{{ $t('Standort') }}</dt><dd>{{ $t('anderer Standort') }}</dd></template>
            </dl>
            <RouterLink v-if="selectedNode.kind !== 'unknown'" :to="{ name: 'device', params: { id: selectedNode.id } }" class="btn-secondary w-full justify-center">{{ $t('Gerät öffnen') }}</RouterLink>
            <p v-else class="text-xs text-gray-500">{{ $t('Per LLDP gemeldet, aber keinem dokumentierten Gerät zuzuordnen.') }}</p>
            <div>
              <div class="label">{{ $t('Verbindungen') }}</div>
              <button v-for="l in nodeLinks" :key="l.id" class="block w-full rounded px-1 py-0.5 text-left hover:bg-gray-900" @click="selected = { type: 'link', id: l.id }">
                <span class="mr-1 inline-block h-2 w-2 rounded-full" :style="{ background: STATE[l.state][0] }" />
                <span class="font-mono text-xs">{{ otherEnd(l, selectedNode.id)[0].port?.name || '?' }}</span>
                → {{ byId[otherEnd(l, selectedNode.id)[1].device_id]?.name }}
                <span class="font-mono text-xs text-gray-500">{{ otherEnd(l, selectedNode.id)[1].port?.name }}</span>
              </button>
            </div>
          </template>
          <template v-else-if="selectedLink">
            <p :style="{ color: STATE[selectedLink.state][0] }">{{ STATE[selectedLink.state][1] }}</p>
            <div v-for="end in [selectedLink.a, selectedLink.b]" :key="end.device_id" class="rounded border border-gray-800 p-2">
              <div class="font-medium">{{ byId[end.device_id]?.name }}</div>
              <div class="font-mono text-xs text-gray-400">{{ end.port?.name || $t('Port unbekannt') }}<template v-if="end.port?.observed_name && end.port.observed_name !== end.port.name"> („{{ end.port.observed_name }}“)</template></div>
              <div v-if="end.port?.speed || end.port?.oper_status" class="text-xs text-gray-500">{{ speedText(end.port.speed) }} {{ end.port.oper_status || '' }}</div>
              <div v-if="vlanText(end.port)" class="text-xs text-gray-500">{{ $t('VLANs {p0}', { p0: vlanText(end.port) }) }} <span v-if="end.port.vlans.source === 'expected'">{{ $t('(Soll)') }}</span></div>
            </div>
            <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-gray-300">
              <template v-if="selectedLink.path.length"><dt class="text-gray-500">{{ $t('Weg') }}</dt><dd>{{ selectedLink.path.join(' → ') }}</dd></template>
              <template v-if="selectedLink.medium"><dt class="text-gray-500">{{ $t('Medium') }}</dt><dd>{{ selectedLink.medium === 'fiber' ? 'LWL' : $t('Kupfer') }}<template v-if="selectedLink.cable_types.length"> ({{ selectedLink.cable_types.join(', ') }})</template></dd></template>
              <template v-if="selectedLink.speed"><dt class="text-gray-500">{{ $t('Speed') }}</dt><dd>{{ speedText(selectedLink.speed) }}</dd></template>
              <template v-if="selectedLink.sources.length"><dt class="text-gray-500">{{ $t('Gemeldet') }}</dt><dd>{{ selectedLink.sources.map((s) => SOURCE[s] || s).join(', ') }}<template v-if="selectedLink.last_seen_at">, {{ formatDate(selectedLink.last_seen_at) }}</template></dd></template>
              <template v-if="selectedLink.planned"><dt class="text-gray-500">{{ $t('Hinweis') }}</dt><dd>{{ $t('enthält geplante Kabel') }}</dd></template>
            </dl>
          </template>
        </aside>
      </div>
      <p class="text-xs text-gray-500">
        {{ $t('Festes Raster: Ebenen ab Router/Firewall, Reihenfolge nach Uplink-Port, gleiche Daten ergeben immer dasselbe Bild. Mausrad zoomt, Ziehen verschiebt, Doppelklick öffnet das Gerät.') }}
      </p>
    </div>
  </div>
</template>
