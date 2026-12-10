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
const cableTypes = ref([])
const error = ref('')
const loading = ref(false)
const filter = reactive({
  q: route.query.q || '', state: route.query.state || '', location_id: route.query.location_id || '',
  port_type: route.query.port_type || 'rj45', cable_type: route.query.cable_type || '', page: Number(route.query.page) || 1,
})
// #28: Standard nur RJ45-Netzwerkdosen; Glas, Kupfer allgemein oder alles zuschaltbar
const PORT_TYPES = { rj45: 'RJ45', copper: 'Kupfer (RJ45, Mgmt)', fiber: 'Glasfaser', all: 'Alle Porttypen' }

const STATE_CLASS = { complete: 'bg-green-900/60 text-green-300', partial: 'bg-amber-900/60 text-amber-300', unlinked: 'bg-gray-800 text-gray-400' }

async function load() {
  error.value = ''
  loading.value = true
  const query = {
    q: filter.q || undefined, state: filter.state || undefined, location_id: filter.location_id || undefined,
    port_type: filter.port_type !== 'rj45' ? filter.port_type : undefined, cable_type: filter.cable_type || undefined,
    page: filter.page > 1 ? filter.page : undefined,
  }
  router.replace({ query })
  try {
    const { data } = await api.get(`/api/v1/customers/${props.id}/portview`, { params: query })
    rows.value = data.data
    info.value = pageInfo(data)
    cableTypes.value = data.cable_types || []
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
let timer
watch(() => [filter.state, filter.location_id, filter.port_type, filter.cable_type], () => { filter.page = 1; load() })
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
        <select v-model="filter.port_type" class="input w-auto" title="Porttyp der Dosen bzw. Patchpanel-Ports">
          <option v-for="(text, key) in PORT_TYPES" :key="key" :value="key">{{ text }}</option>
        </select>
        <select v-model="filter.cable_type" class="input w-auto" title="Kabeltyp auf der Strecke">
          <option value="">Alle Kabeltypen</option>
          <option v-for="t in cableTypes" :key="t" :value="t">{{ t }}</option>
          <option value="-">Ohne Kabeltyp</option>
        </select>
      </div>

      <!-- Mobil: eine Karte je Kette, Dose oben, darunter Patchfeld → Switch → Endgerät -->
      <div class="space-y-2 md:hidden" :class="loading && 'opacity-60'">
        <div v-for="(r, i) in rows" :key="'m' + i" class="card space-y-1 p-3 text-sm">
          <div class="flex items-baseline justify-between gap-2">
            <RouterLink v-if="r.outlet" :to="{ name: 'device', params: { id: r.outlet.device.id }, query: { port: r.outlet.id } }" class="font-medium text-white">{{ r.outlet.name }}</RouterLink>
            <span v-else class="text-gray-500">ohne Dose</span>
            <span class="shrink-0">
              <span class="rounded px-1.5 py-0.5 text-xs" :class="STATE_CLASS[r.state]">{{ STATE_LABELS[r.state] || r.state }}</span>
              <span v-if="r.planned_only" class="ml-1 rounded bg-amber-900/60 px-1.5 py-0.5 text-xs text-amber-300">geplant</span>
            </span>
          </div>
          <div v-if="r.outlet?.device.location" class="text-xs text-gray-500">{{ r.outlet.device.location }}</div>
          <dl class="grid grid-cols-[6rem_1fr] gap-x-2 gap-y-1 pt-1">
            <template v-if="r.patchpanel">
              <dt class="text-xs text-gray-500">Patchpanel</dt>
              <dd><RouterLink :to="{ name: 'device', params: { id: r.patchpanel.device.id }, query: { port: r.patchpanel.id } }" class="text-gray-200">{{ r.patchpanel.device.name }} · {{ r.patchpanel.name }}</RouterLink></dd>
            </template>
            <template v-if="r.switch">
              <dt class="text-xs text-gray-500">Switch</dt>
              <dd>
                <RouterLink :to="{ name: 'device', params: { id: r.switch.device.id }, query: { port: r.switch.id } }" class="text-gray-200">{{ r.switch.device.name }} · {{ r.switch.name }}</RouterLink>
                <span v-if="r.switch.vlan" class="ml-1.5 rounded px-1.5 py-0.5 text-xs font-medium text-white" :style="{ background: vlanColor(r.switch.vlan, vlans) }">{{ r.switch.vlan }}</span>
                <span v-if="r.switch.oper_status" class="ml-1 inline-block h-2 w-2 rounded-full" :class="r.switch.oper_status === 'up' ? 'bg-green-500' : 'bg-red-500/70'" />
              </dd>
            </template>
            <template v-if="r.end_device">
              <dt class="text-xs text-gray-500">Endgerät</dt>
              <dd>
                <RouterLink :to="{ name: 'device', params: { id: r.end_device.device.id } }" class="text-gray-200">{{ r.end_device.device.name }}</RouterLink>
                <div class="text-xs text-gray-500">{{ [r.end_device.mac_address, r.end_device.ip].filter(Boolean).join(' · ') }}</div>
              </dd>
            </template>
            <template v-if="r.cable_types?.length">
              <dt class="text-xs text-gray-500">Kabel</dt>
              <dd class="text-xs text-gray-400">{{ r.cable_types.join(', ') }}</dd>
            </template>
          </dl>
        </div>
        <p v-if="!rows.length && !loading" class="py-6 text-center text-sm text-gray-500">Keine Ketten gefunden.</p>
      </div>

      <div class="card hidden overflow-x-auto p-0 md:block" :class="loading && 'opacity-60'">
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
