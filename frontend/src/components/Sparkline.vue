<script setup>
// Kleiner Verlauf für Kennzahl-Kacheln (#20): eine Linie, letzter Punkt betont, keine Achsen
import { computed } from 'vue'

const props = defineProps({ values: { type: Array, default: () => [] } })
const W = 96
const H = 28
const path = computed(() => {
  const v = props.values.filter((n) => n !== null && n !== undefined)
  if (v.length < 2) return null
  const min = Math.min(...v)
  const max = Math.max(...v)
  const span = max - min || 1
  const pts = v.map((n, i) => [3 + (i * (W - 6)) / (v.length - 1), H - 4 - ((n - min) / span) * (H - 8)])
  return { d: pts.map(([x, y], i) => `${i ? 'L' : 'M'}${x.toFixed(1)},${y.toFixed(1)}`).join(' '), last: pts.at(-1) }
})
</script>

<template>
  <svg v-if="path" :width="W" :height="H" :viewBox="`0 0 ${W} ${H}`" class="shrink-0" aria-hidden="true">
    <path :d="path.d" fill="none" class="stroke-gray-600" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round" />
    <circle :cx="path.last[0]" :cy="path.last[1]" r="3" class="fill-blue-500 stroke-gray-950" stroke-width="1.5" />
  </svg>
</template>
