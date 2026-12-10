<script setup>
import { ChevronLeft, ChevronRight } from '@lucide/vue'

defineProps({ info: { type: Object, default: null } })
defineEmits(['page'])
</script>

<template>
  <div v-if="info && info.last > 1" class="flex items-center justify-end gap-2 text-sm text-gray-400">
    <span>Seite {{ info.page }} von {{ info.last }} · {{ info.total }} Einträge</span>
    <button class="btn-secondary px-2" :disabled="info.page <= 1" title="Vorherige Seite" aria-label="Vorherige Seite" @click="$emit('page', info.page - 1)"><ChevronLeft class="h-4 w-4" /></button>
    <button class="btn-secondary px-2" :disabled="info.page >= info.last" title="Nächste Seite" aria-label="Nächste Seite" @click="$emit('page', info.page + 1)"><ChevronRight class="h-4 w-4" /></button>
  </div>
</template>
