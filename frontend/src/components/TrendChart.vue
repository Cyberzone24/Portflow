<script setup>
// Verlauf einer Kennzahl (#20): Linie mit Fläche, Fadenkreuz und Tooltip; Pfeiltasten wandern über die Tage
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { formatDay } from '../utils/stats'
import { intlLocale } from '../i18n'

const props = defineProps({
  points: { type: Array, required: true }, // [{ day: 'YYYY-MM-DD', value: number }]
  label: { type: String, required: true },
})

const box = ref(null)
const width = ref(600)
const H = 220
const PAD = { top: 16, right: 16, bottom: 28, left: 44 }
const active = ref(null)
let observer
onMounted(() => {
  observer = new ResizeObserver(([e]) => (width.value = Math.max(280, e.contentRect.width)))
  observer.observe(box.value)
})
onBeforeUnmount(() => observer?.disconnect())

// Achse ab 0 mit runden Schritten
const ticks = computed(() => {
  const max = Math.max(1, ...props.points.map((p) => p.value ?? 0))
  const raw = max / 4
  const mag = 10 ** Math.floor(Math.log10(raw))
  const step = [1, 2, 2.5, 5, 10].map((m) => m * mag).find((s) => s >= raw)
  const top = Math.ceil(max / step) * step
  return Array.from({ length: Math.round(top / step) + 1 }, (_, i) => +(i * step).toFixed(6))
})
const yMax = computed(() => ticks.value.at(-1))
const innerW = computed(() => width.value - PAD.left - PAD.right)
const innerH = H - PAD.top - PAD.bottom

// Tage auf der Zeitachse (Lücken bleiben Lücken in der Zeit, die Linie verbindet die vorhandenen Punkte)
const t0 = computed(() => Date.parse(props.points[0]?.day))
const t1 = computed(() => Date.parse(props.points.at(-1)?.day))
const x = (day) => PAD.left + (t1.value > t0.value ? ((Date.parse(day) - t0.value) / (t1.value - t0.value)) * innerW.value : innerW.value / 2)
const y = (v) => PAD.top + innerH - (v / yMax.value) * innerH

const coords = computed(() => props.points.map((p) => ({ ...p, x: x(p.day), y: y(p.value ?? 0) })))
const line = computed(() => coords.value.map((c, i) => `${i ? 'L' : 'M'}${c.x.toFixed(1)},${c.y.toFixed(1)}`).join(' '))
const area = computed(() => {
  const c = coords.value
  if (c.length < 2) return ''
  return `${line.value} L${c.at(-1).x.toFixed(1)},${PAD.top + innerH} L${c[0].x.toFixed(1)},${PAD.top + innerH} Z`
})
const xTicks = computed(() => {
  const c = coords.value
  if (c.length < 2) return c
  const mid = c[Math.floor((c.length - 1) / 2)]
  return [c[0], mid, c.at(-1)].filter((t, i, a) => a.findIndex((o) => o.day === t.day) === i)
})
const fmt = (n) => new Intl.NumberFormat(intlLocale()).format(n)

function pick(event) {
  const rect = event.currentTarget.getBoundingClientRect()
  const px = ((event.clientX - rect.left) / rect.width) * width.value
  let best = 0
  coords.value.forEach((c, i) => {
    if (Math.abs(c.x - px) < Math.abs(coords.value[best].x - px)) best = i
  })
  active.value = best
}
function key(event) {
  const n = coords.value.length
  if (!n) return
  if (event.key === 'ArrowLeft') active.value = Math.max(0, (active.value ?? n) - 1)
  else if (event.key === 'ArrowRight') active.value = Math.min(n - 1, (active.value ?? -1) + 1)
  else if (event.key === 'Escape') active.value = null
  else return
  event.preventDefault()
}
const current = computed(() => (active.value !== null ? coords.value[active.value] : null))
const tipLeft = computed(() => current.value && Math.min(Math.max(current.value.x / width.value, 0.12), 0.88) * 100)
</script>

<template>
  <div ref="box" class="relative">
    <svg
      :viewBox="`0 0 ${width} ${H}`"
      :width="width"
      :height="H"
      class="block max-w-full touch-none outline-none focus-visible:ring-2 focus-visible:ring-blue-500 rounded"
      role="img"
      tabindex="0"
      :aria-label="$t('{label}: Verlauf über {n} Tage, zuletzt {value}', { label, n: points.length, value: fmt(points.at(-1)?.value ?? 0) })"
      @pointermove="pick"
      @pointerleave="active = null"
      @keydown="key"
      @blur="active = null"
    >
      <g class="text-[11px]">
        <template v-for="t in ticks" :key="t">
          <line :x1="PAD.left" :x2="width - PAD.right" :y1="y(t)" :y2="y(t)" class="stroke-gray-800" stroke-width="1" />
          <text :x="PAD.left - 8" :y="y(t) + 4" text-anchor="end" class="fill-gray-500 tabular-nums">{{ fmt(t) }}</text>
        </template>
        <text
          v-for="(t, i) in xTicks"
          :key="t.day"
          :x="t.x"
          :y="H - 8"
          :text-anchor="xTicks.length > 1 && i === 0 ? 'start' : xTicks.length > 1 && i === xTicks.length - 1 ? 'end' : 'middle'"
          class="fill-gray-500"
        >{{ formatDay(t.day) }}</text>
      </g>
      <path v-if="area" :d="area" class="fill-blue-500/10" />
      <path v-if="coords.length > 1" :d="line" fill="none" class="stroke-blue-500" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
      <line v-if="current" :x1="current.x" :x2="current.x" :y1="PAD.top" :y2="PAD.top + innerH" class="stroke-gray-600" stroke-width="1" />
      <circle
        v-for="c in coords.length === 1 ? coords : [coords.at(-1), current].filter(Boolean)"
        :key="c.day"
        :cx="c.x"
        :cy="c.y"
        r="4"
        class="fill-blue-500 stroke-gray-950"
        stroke-width="2"
      />
      <!-- Wert am Linienende -->
      <text v-if="coords.length && !current" :x="Math.min(coords.at(-1).x, width - PAD.right)" :y="coords.at(-1).y - 10" text-anchor="end" class="fill-gray-200 text-xs font-medium tabular-nums">{{ fmt(coords.at(-1).value ?? 0) }}</text>
    </svg>
    <div
      v-if="current"
      class="pointer-events-none absolute top-1 -translate-x-1/2 rounded-lg border border-gray-800 bg-gray-900 px-3 py-1.5 text-xs shadow-lg"
      :style="{ left: `${tipLeft}%` }"
      role="status"
    >
      <div class="flex items-center gap-2"><span class="h-0.5 w-3 rounded bg-blue-500" /><span class="font-semibold text-white tabular-nums">{{ fmt(current.value ?? 0) }}</span></div>
      <div class="text-gray-400">{{ label }} · {{ formatDay(current.day, true) }}</div>
    </div>
  </div>
</template>
