<script setup>
import { onMounted, ref } from 'vue'
import api, { errorMessage } from '../utils/api'
import { SOURCE_LABELS, formatDate, label, pageInfo } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'

const props = defineProps({ id: { type: String, required: true } })
const entries = ref([])
const info = ref(null)
const error = ref('')

async function load(page = 1) {
  error.value = ''
  try {
    const { data } = await api.get(`/api/v1/customers/${props.id}/journal`, { params: { page, per_page: 50 } })
    entries.value = data.data
    info.value = pageInfo(data)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function subjectLink(e) {
  if (e.subject_type === 'Device') return { name: 'device', params: { id: e.subject_id } }
  return null
}

onMounted(() => load())
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-4">
      <ErrorBox :message="error" />
      <p class="text-sm text-gray-400">Fachliche Vorgänge: Erfassungen, neue Geräte aus UniFi, Firmware- und VLAN-Änderungen, übernommene Abweichungen.</p>
      <div class="card divide-y divide-gray-800 p-0">
        <div v-for="e in entries" :key="e.id" class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-2 text-sm">
          <div class="min-w-0 [overflow-wrap:anywhere]">
            <RouterLink v-if="subjectLink(e)" :to="subjectLink(e)" class="hover:text-blue-400">{{ e.message }}</RouterLink>
            <span v-else>{{ e.message }}</span>
          </div>
          <div class="whitespace-nowrap text-xs text-gray-500">
            {{ label(SOURCE_LABELS, e.source) }}<template v-if="e.user"> · {{ e.user.name }}</template> · {{ formatDate(e.created_at) }}
          </div>
        </div>
        <p v-if="!entries.length" class="px-4 py-3 text-sm text-gray-500">Noch keine Einträge.</p>
      </div>
      <Pager :info="info" @page="load" />
    </div>
  </div>
</template>
