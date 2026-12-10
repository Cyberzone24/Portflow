<script setup>
import { onMounted, ref, watch } from 'vue'
import { Cable } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { t } from '../i18n'

const props = defineProps({ portId: { type: String, required: true } })
const trace = ref(null)
const error = ref('')

const STOPS = {
  dead_end: t('Ende (nicht weiter verbunden)'),
  dangling_cable: t('Kabel ohne Gegenstelle'),
  cycle: t('Schleife erkannt'),
  unresolved: t('Gegenstelle unbekannt'),
  max_hops: t('Abbruch nach zu vielen Stationen'),
}

async function load() {
  error.value = ''
  trace.value = null
  try {
    trace.value = (await api.get(`/api/v1/ports/${props.portId}/trace`)).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)
watch(() => props.portId, load)
</script>

<template>
  <div class="text-sm">
    <p v-if="error" class="text-red-400">{{ error }}</p>
    <p v-else-if="!trace" class="text-gray-500">{{ $t('Kabelweg wird ermittelt …') }}</p>
    <template v-else>
      <p v-if="!trace.branches.length && !trace.notes?.length" class="text-gray-500">{{ $t('Port ist nicht verbunden.') }}</p>
      <div v-for="(branch, i) in trace.branches" :key="i" class="mb-2 flex flex-wrap items-center gap-1">
        <span class="rounded bg-gray-800 px-2 py-0.5">{{ trace.start.device.name }} · {{ trace.start.name }}</span>
        <template v-for="(hop, j) in branch" :key="j">
          <span class="flex items-center gap-1 text-xs" :class="hop.cable?.planned_only ? 'text-amber-400' : 'text-gray-500'" :title="hop.cable?.planned_only ? $t('nur geplant (Soll)') : hop.cable?.cable_type">
            <Cable class="h-3.5 w-3.5" />{{ hop.cable?.cable_name || '' }}
          </span>
          <RouterLink v-if="hop.port" :to="{ name: 'device', params: { id: hop.port.device.id }, query: { port: hop.port.id } }" class="rounded bg-gray-800 px-2 py-0.5 hover:bg-gray-700" :title="hop.port.device.location">
            {{ hop.port.device.name }} · {{ hop.port.name }}
          </RouterLink>
          <span v-if="hop.stop" class="text-xs text-gray-500">({{ STOPS[hop.stop] || hop.stop }})</span>
        </template>
      </div>
      <p v-for="n in trace.notes" :key="n" class="text-xs text-amber-400">{{ n }}</p>
    </template>
  </div>
</template>
