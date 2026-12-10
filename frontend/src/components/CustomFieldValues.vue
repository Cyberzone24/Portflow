<script setup>
import { formatCustom } from '../utils/customFields'

// Anzeige gesetzter eigener Felder als dt/dd-Paare (für vorhandene dl-Raster)
defineProps({ fields: { type: Array, required: true }, values: { type: Object, default: () => ({}) } })
</script>

<template>
  <template v-for="f in fields" :key="f.key">
    <div v-if="formatCustom(f, values?.[f.key]) !== null" :title="f.description || undefined">
      <dt class="text-xs text-gray-500">{{ f.label }}</dt>
      <dd class="break-words text-gray-200">
        <a v-if="f.type === 'url'" :href="values[f.key]" target="_blank" rel="noopener noreferrer" class="text-blue-400 hover:text-blue-300">{{ values[f.key] }}</a>
        <template v-else>{{ formatCustom(f, values[f.key]) }}</template>
      </dd>
    </div>
  </template>
</template>
