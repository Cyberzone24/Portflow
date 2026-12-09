<script setup>
import { onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Search } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { pageInfo, STATE_LABELS, useVlanDirectory, vlanColor } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'

const props = defineProps({ id: { type: String, required: true } })
const vlans = useVlanDirectory(props.id)
const route = useRoute()
const router = useRouter()

const rows = ref([])
const info = ref(null)
const locations = ref([])
const error = ref('')
const loading = ref(false)
const filter = reactive({ q: route.query.q || '', state: route.query.state || '', location_id: route.query.location_id || '', page: Number(route.query.page) || 1 })

const STATE_CLASS = { complete: 'bg-green-900/60 text-green-300', partial: 'bg-amber-900/60 text-amber-300', unlinked: 'bg-gray-800 text-gray-400' }

async function load() {
  error.value = ''
  loading.value = true
  const query = { q: filter.q || undefined, state: filter.state || undefined, location_id: filter.location_id || undefined, page: filter.page > 1 ? filter.page : undefined }
  router.replace({ query })
  try {
    const { data } = await api.get(`/api/v1/customers/${props.id}/portview`, { params: query })
    rows.value = data.data
    info.value = pageInfo(data)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
let timer
watch(() => [filter.state, filter.location_id], () => { filter.page = 1; load() })
watch(() => filter.q, () => { clearTimeout(timer); timer = setTimeout(() => { filter.page = 1; load() }, 250) })

onMounted(async () => {
  load()
  try {
    locations.value = (await api.get(`/api/v1/customers/${props.id}/locations`)).data.data.filter((l) => l.type !== 'rack')
  } catch {
    /* Filter bleibt leer */
  }
})
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-4">
      <ErrorBox :message="error" />
      <div class="flex flex-wrap gap-2">
        <div class="relative min-w-48 flex-1">
          <Search class="absolute left-3 top-2.5 h-4 w-4 text-gray-500" />
          <input v-model="filter.q" class="input pl-9" placeholder="Dose, Raum, Switch, Endgerät, MAC, IP" />
        </div>
        <select v-model="filter.state" class="input w-auto">
          <option value="">Alle Ketten</option>
          <option v-for="(text, key) in STATE_LABELS" :key="key" :value="key">{{ text }}</option>
        </select>
        <select v-model="filter.location_id" class="input w-auto max-w-72">
          <option value="">Alle Orte</option>
          <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.path }}</option>
        </select>
      </div>

      <div class="card overflow-x-auto p-0" :class="loading && 'opacity-60'">
        <table class="w-full text-sm">
          <thead class="table-head">
            <tr><th class="px-3 py-2">Raum / Dose</th><th class="px-3 py-2">Patchpanel</th><th class="px-3 py-2">Switch</th><th class="px-3 py-2">Endgerät</th><th class="px-3 py-2">Kette</th></tr>
          </thead>
          <tbody class="divide-y divide-gray-800">
            <tr v-for="(r, i) in rows" :key="i" class="align-top">
              <td class="px-3 py-2">
                <template v-if="r.outlet">
                  <RouterLink :to="{ name: 'device', params: { id: r.outlet.device.id }, query: { port: r.outlet.id } }" class="font-medium hover:text-blue-400">{{ r.outlet.name }}</RouterLink>
                  <div class="text-xs text-gray-500">{{ r.outlet.device.location }}</div>
                </template>
                <span v-else class="text-gray-600">–</span>
              </td>
              <td class="px-3 py-2">
                <template v-if="r.patchpanel">
                  <RouterLink :to="{ name: 'device', params: { id: r.patchpanel.device.id }, query: { port: r.patchpanel.id } }" class="hover:text-blue-400">{{ r.patchpanel.device.name }} · {{ r.patchpanel.name }}</RouterLink>
                </template>
                <span v-else class="text-gray-600">–</span>
              </td>
              <td class="px-3 py-2">
                <template v-if="r.switch">
                  <RouterLink :to="{ name: 'device', params: { id: r.switch.device.id }, query: { port: r.switch.id } }" class="hover:text-blue-400">{{ r.switch.device.name }} · {{ r.switch.name }}</RouterLink>
                  <span v-if="r.switch.vlan" class="ml-1.5 rounded px-1.5 py-0.5 text-xs font-medium text-white" :style="{ background: vlanColor(r.switch.vlan, vlans) }" :title="vlans[r.switch.vlan]?.name || `VLAN ${r.switch.vlan}`">{{ r.switch.vlan }}</span>
                  <span v-if="r.switch.oper_status" class="ml-1 inline-block h-2 w-2 rounded-full" :class="r.switch.oper_status === 'up' ? 'bg-green-500' : 'bg-red-500/70'" :title="r.switch.oper_status" />
                </template>
                <span v-else class="text-gray-600">–</span>
              </td>
              <td class="px-3 py-2">
                <template v-if="r.end_device">
                  <RouterLink :to="{ name: 'device', params: { id: r.end_device.device.id } }" class="hover:text-blue-400">{{ r.end_device.device.name }}</RouterLink>
                  <div class="text-xs text-gray-500">{{ [r.end_device.mac_address, r.end_device.ip].filter(Boolean).join(' · ') }}</div>
                </template>
                <span v-else class="text-gray-600">–</span>
              </td>
              <td class="whitespace-nowrap px-3 py-2">
                <span class="rounded px-1.5 py-0.5 text-xs" :class="STATE_CLASS[r.state]">{{ STATE_LABELS[r.state] || r.state }}</span>
                <span v-if="r.planned_only" class="ml-1 rounded bg-amber-900/60 px-1.5 py-0.5 text-xs text-amber-300">geplant</span>
                <div v-if="r.cable_types?.length" class="text-xs text-gray-500">{{ r.cable_types.join(', ') }}</div>
              </td>
            </tr>
            <tr v-if="!rows.length && !loading"><td colspan="5" class="px-3 py-3 text-gray-500">Keine Ketten gefunden.</td></tr>
          </tbody>
        </table>
      </div>
      <Pager :info="info" @page="(p) => { filter.page = p; load() }" />
    </div>
  </div>
</template>
