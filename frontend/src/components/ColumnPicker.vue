<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { Columns3 } from '@lucide/vue'

// Auswahl der sichtbaren Spalten; columns kommt aus useColumns()
defineProps({ columns: { type: Object, required: true } })
const open = ref(false)
const root = ref(null)
function outside(e) {
  if (root.value && !root.value.contains(e.target)) open.value = false
}
document.addEventListener('click', outside)
onBeforeUnmount(() => document.removeEventListener('click', outside))
</script>

<template>
  <div ref="root" class="relative">
    <button type="button" class="btn-secondary" :title="$t('Spalten auswählen')" @click="open = !open"><Columns3 class="h-4 w-4" /> {{ $t('Spalten') }}</button>
    <div v-if="open" class="absolute right-0 z-20 mt-1 w-56 space-y-1 rounded-lg border border-gray-800 bg-gray-950 p-3 text-sm shadow-xl">
      <label v-for="c in columns.defs" :key="c.key" class="flex items-center gap-2" :class="c.fixed ? 'text-gray-500' : 'text-gray-300'">
        <input type="checkbox" :checked="columns.show(c.key)" :disabled="c.fixed" @change="columns.toggle(c.key)" /> {{ c.label }}
      </label>
      <button v-if="columns.customized.value" type="button" class="mt-1 text-xs text-blue-400 hover:text-blue-300" @click="columns.reset()">{{ $t('Standard wiederherstellen') }}</button>
    </div>
  </div>
</template>
