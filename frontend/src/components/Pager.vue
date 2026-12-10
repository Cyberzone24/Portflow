<script setup>
import { ChevronLeft, ChevronRight } from '@lucide/vue'

defineProps({ info: { type: Object, default: null } })
defineEmits(['page'])
</script>

<template>
  <div v-if="info && info.last > 1" class="flex items-center justify-end gap-2 text-sm text-gray-400">
    <span>{{ $t('Seite {page} von {last} · {total} Einträge', { page: info.page, last: info.last, total: info.total }) }}</span>
    <button class="btn-secondary px-2" :disabled="info.page <= 1" :title="$t('Vorherige Seite')" :aria-label="$t('Vorherige Seite')" @click="$emit('page', info.page - 1)"><ChevronLeft class="h-4 w-4" /></button>
    <button class="btn-secondary px-2" :disabled="info.page >= info.last" :title="$t('Nächste Seite')" :aria-label="$t('Nächste Seite')" @click="$emit('page', info.page + 1)"><ChevronRight class="h-4 w-4" /></button>
  </div>
</template>
