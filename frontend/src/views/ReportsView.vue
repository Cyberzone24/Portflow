<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { errorMessage } from '../utils/api'
import { SOURCE_LABELS, formatDate, label, pageInfo } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const route = useRoute()
const router = useRouter()

const REPORTS = {
  stale: t('Ungenutzte Ports'),
  clients: t('Clients je Port'),
  topology: t('LLDP-Topologie'),
  unknown: t('Unbekannte Interfaces'),
  runs: t('Läufe'),
}
const report = computed(() => (REPORTS[route.query.r] ? route.query.r : 'stale'))

const rows = ref([])
const info = ref(null)
const extra = ref({})
const error = ref('')
const loading = ref(false)
const days = ref(null)
const q = ref('')
const ifClass = ref('')
const runType = ref('')

const TOPO = {
  documented: [t('dokumentiert'), 'text-green-400'],
  mismatch: [t('Kabelweg endet woanders'), 'text-red-400'],
  undocumented: [t('nicht dokumentiert'), 'text-yellow-400'],
  unknown_device: [t('Gegenüber unbekannt'), 'text-gray-400'],
}
const IF_CLASS = { physical: t('Physisch'), mgmt: 'Management', virtual: t('Virtuell (VLAN, LAG, Tunnel)'), system: t('System (Loopback, NULL, CPU)') }
const RUN_STATUS = { done: 'text-green-400', failed: 'text-red-400', expired: 'text-gray-500', cancelled: 'text-gray-500', queued: 'text-blue-400', running: 'text-blue-400' }

async function load(page = 1) {
  error.value = ''
  loading.value = true
  const base = `/api/v1/customers/${props.id}/reports`
  try {
    let res
    if (report.value === 'stale') res = await api.get(`${base}/stale-ports`, { params: { days: days.value || undefined } })
    else if (report.value === 'clients') res = await api.get(`${base}/clients`, { params: { q: q.value || undefined, page, per_page: 50 } })
    else if (report.value === 'topology') res = await api.get(`${base}/topology`)
    else if (report.value === 'unknown') res = await api.get(`${base}/unknown-interfaces`, { params: { class: ifClass.value || undefined } })
    else res = await api.get(`${base}/runs`, { params: { type: runType.value || undefined, page } })
    rows.value = res.data.data
    info.value = res.data.meta ? pageInfo(res.data) : null
    extra.value = res.data
    if (report.value === 'stale' && !days.value) days.value = res.data.days
  } catch (e) {
    error.value = errorMessage(e)
    rows.value = []
  } finally {
    loading.value = false
  }
}

function select(r) {
  router.replace({ query: { ...route.query, r } })
}
function runSummary(j) {
  const r = j.result || {}
  if (j.type === 'snmp') return [r.ports != null && t('{n} Ports', { n: r.ports }), r.clients && t('{n} Clients', { n: r.clients }), r.neighbors && `${r.neighbors} LLDP`, r.unknown_interfaces && t('{n} ohne Port', { n: r.unknown_interfaces })].filter(Boolean).join(' · ')
  return [r.hosts != null && t('{n} Hosts', { n: r.hosts }), r.services && t('{n} Ports', { n: r.services }), r.versions && t('{n} Versionen', { n: r.versions })].filter(Boolean).join(' · ')
}
function runTarget(j) {
  return j.type === 'snmp' ? `${j.params?.device || ''} (${j.params?.host || ''})` : (j.params?.targets || []).join(', ')
}

let timer = null
watch(q, () => {
  clearTimeout(timer)
  timer = setTimeout(() => load(), 300)
})
watch(report, () => {
  rows.value = []
  load()
})
onMounted(() => load())
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-4">
      <nav class="flex flex-wrap gap-2">
        <button v-for="(l, key) in REPORTS" :key="key" class="rounded-full px-3 py-1 text-sm" :class="report === key ? 'bg-blue-600 text-white' : 'bg-gray-800 text-gray-300 hover:bg-gray-700'" @click="select(key)">{{ l }}</button>
      </nav>
      <ErrorBox :message="error" />

      <!-- Ungenutzte Ports -->
      <template v-if="report === 'stale'">
        <div class="flex flex-wrap items-center gap-3 text-sm text-gray-400">
          <span>{{ $t('Ports von Switches, Routern und APs, die beobachtet werden, aber seit mindestens') }}</span>
          <input v-model.number="days" type="number" min="1" class="input w-24" @change="load()" />
          <span>{{ $t('Tagen nicht aktiv waren (Port oben oder Datenverkehr). {length} Ports.', { length: rows.length }) }}</span>
        </div>
        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Gerät') }}</th><th class="px-4 py-2">{{ $t('Port') }}</th><th class="px-4 py-2">{{ $t('Zuletzt aktiv') }}</th><th class="px-4 py-2">{{ $t('Status') }}</th><th class="px-4 py-2">{{ $t('Kabel') }}</th><th class="px-4 py-2">{{ $t('Beschreibung') }}</th></tr></thead>
            <tbody>
              <tr v-for="p in rows" :key="p.id" class="border-b border-gray-900">
                <td class="px-4 py-2"><RouterLink :to="{ name: 'device', params: { id: p.device.id } }" class="hover:text-blue-400">{{ p.device.name }}</RouterLink><div v-if="p.device.location" class="text-xs text-gray-500">{{ p.device.location }}</div></td>
                <td class="px-4 py-2 font-mono">{{ p.name }}</td>
                <td class="px-4 py-2">{{ p.last_active_on ? $t('{date} ({n} Tage)', { date: formatDate(p.last_active_on), n: p.idle_days }) : $t('nie gesehen') }}</td>
                <td class="px-4 py-2 text-gray-400">{{ p.admin_status === 'down' ? $t('abgeschaltet') : p.oper_status || '–' }}</td>
                <td class="px-4 py-2">{{ p.connected ? $t('dokumentiert') : '–' }}</td>
                <td class="px-4 py-2 text-gray-400">{{ p.description }}</td>
              </tr>
            </tbody>
          </table>
          <p v-if="!rows.length && !loading" class="px-4 py-3 text-sm text-gray-500">{{ $t('Keine ungenutzten Ports.') }}</p>
        </div>
      </template>

      <!-- Clients -->
      <template v-else-if="report === 'clients'">
        <input v-model="q" class="input max-w-md" :placeholder="$t('Suche: MAC (auch Teil), IP, Hostname, VLAN, Gerät')" />
        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('MAC') }}</th><th class="px-4 py-2">{{ $t('IP') }}</th><th class="px-4 py-2">{{ $t('Hostname') }}</th><th class="px-4 py-2">{{ $t('VLAN') }}</th><th class="px-4 py-2">{{ $t('Gerät · Port') }}</th><th class="px-4 py-2">{{ $t('Quelle') }}</th><th class="px-4 py-2">{{ $t('Zuletzt gesehen') }}</th></tr></thead>
            <tbody>
              <tr v-for="n in rows" :key="n.id" class="border-b border-gray-900">
                <td class="px-4 py-2 font-mono">{{ n.mac_address }}</td>
                <td class="px-4 py-2 font-mono">{{ n.ip || '–' }}</td>
                <td class="px-4 py-2">{{ n.hostname || '–' }}</td>
                <td class="px-4 py-2">{{ n.vlan ?? '–' }}</td>
                <td class="px-4 py-2"><RouterLink :to="{ name: 'device', params: { id: n.device.id } }" class="hover:text-blue-400">{{ n.device.name }}</RouterLink> · <span class="font-mono">{{ n.port.name }}</span></td>
                <td class="px-4 py-2 text-gray-400">{{ label(SOURCE_LABELS, n.source) }}</td>
                <td class="px-4 py-2 text-gray-400">{{ formatDate(n.last_seen_at) }}</td>
              </tr>
            </tbody>
          </table>
          <p v-if="!rows.length && !loading" class="px-4 py-3 text-sm text-gray-500">{{ $t('Keine Clients gefunden.') }}</p>
        </div>
        <Pager :info="info" @page="load" />
      </template>

      <!-- Topologie -->
      <template v-else-if="report === 'topology'">
        <p class="text-sm text-gray-400">
          {{ $t('LLDP-Nachbarn aus UniFi, SNMP und CLI, verglichen mit der Kabelverfolgung (auch über Patchfelder).') }}
          <RouterLink :to="{ name: 'customer-topology', params: { id } }" class="text-blue-400 hover:underline">{{ $t('Als Grafik anzeigen') }}</RouterLink>
        </p>
        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Gerät · Port') }}</th><th class="px-4 py-2">{{ $t('Nachbar') }}</th><th class="px-4 py-2">{{ $t('Nachbar-Port') }}</th><th class="px-4 py-2">{{ $t('Doku') }}</th><th class="px-4 py-2">{{ $t('Quelle') }}</th></tr></thead>
            <tbody>
              <tr v-for="n in rows" :key="n.id" class="border-b border-gray-900">
                <td class="px-4 py-2"><RouterLink :to="{ name: 'device', params: { id: n.local.device.id } }" class="hover:text-blue-400">{{ n.local.device.name }}</RouterLink> · <span class="font-mono">{{ n.local.port.name }}</span></td>
                <td class="px-4 py-2">
                  <RouterLink v-if="n.remote.device" :to="{ name: 'device', params: { id: n.remote.device.id } }" class="hover:text-blue-400">{{ n.remote.device.name }}</RouterLink>
                  <span v-else>{{ n.remote.sys_name || n.remote.chassis_id }}</span>
                  <div class="text-xs text-gray-500">{{ [n.remote.mgmt_ip, n.remote.chassis_id].filter(Boolean).join(' · ') }}</div>
                </td>
                <td class="px-4 py-2 font-mono">{{ n.remote.port?.name || n.remote.port_id }}<div v-if="n.remote.port_desc && n.remote.port_desc !== n.remote.port_id" class="font-sans text-xs text-gray-500">{{ n.remote.port_desc }}</div></td>
                <td class="px-4 py-2" :class="TOPO[n.state]?.[1]">{{ TOPO[n.state]?.[0] || n.state }}</td>
                <td class="px-4 py-2 text-gray-400">{{ label(SOURCE_LABELS, n.source) }} · {{ formatDate(n.last_seen_at) }}</td>
              </tr>
            </tbody>
          </table>
          <p v-if="!rows.length && !loading" class="px-4 py-3 text-sm text-gray-500">{{ $t('Keine LLDP-Nachbarn bekannt.') }}</p>
        </div>
      </template>

      <!-- Unbekannte Interfaces -->
      <template v-else-if="report === 'unknown'">
        <div class="flex flex-wrap items-center gap-3">
          <select v-model="ifClass" class="input w-auto" @change="load()">
            <option value="">{{ $t('Alle Klassen') }}</option>
            <option v-for="(l, key) in IF_CLASS" :key="key" :value="key">{{ l }} ({{ extra.counts?.[key] || 0 }})</option>
          </select>
          <span class="text-sm text-gray-400">{{ $t('Interfaces aus der letzten SNMP-Abfrage ohne passenden Port. Physische Interfaces sollten als Port angelegt werden.') }}</span>
        </div>
        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Gerät') }}</th><th class="px-4 py-2">{{ $t('Interface') }}</th><th class="px-4 py-2">{{ $t('Beschreibung') }}</th><th class="px-4 py-2">{{ $t('Klasse') }}</th><th class="px-4 py-2">{{ $t('Status') }}</th><th class="px-4 py-2">{{ $t('ifIndex') }}</th></tr></thead>
            <tbody>
              <tr v-for="i in rows" :key="`${i.target_id}-${i.index}`" class="border-b border-gray-900">
                <td class="px-4 py-2"><RouterLink v-if="i.device" :to="{ name: 'device', params: { id: i.device.id } }" class="hover:text-blue-400">{{ i.device.name }}</RouterLink></td>
                <td class="px-4 py-2 font-mono">{{ i.name }}</td>
                <td class="px-4 py-2 text-gray-400">{{ [i.alias, i.descr].filter(Boolean).join(' · ') }}</td>
                <td class="px-4 py-2">{{ IF_CLASS[i.class] || i.class }}</td>
                <td class="px-4 py-2 text-gray-400">{{ i.admin === 'down' ? $t('abgeschaltet') : i.oper || '–' }}{{ i.speed ? $t(' · {n} Mbit/s', { n: i.speed }) : '' }}</td>
                <td class="px-4 py-2 text-gray-500">{{ i.index }}</td>
              </tr>
            </tbody>
          </table>
          <p v-if="!rows.length && !loading" class="px-4 py-3 text-sm text-gray-500">{{ $t('Keine unbekannten Interfaces.') }}</p>
        </div>
      </template>

      <!-- Läufe -->
      <template v-else>
        <select v-model="runType" class="input w-auto" @change="load()">
          <option value="">{{ $t('Alle Typen') }}</option>
          <option v-for="(l, key) in extra.types" :key="key" :value="key">{{ l }}</option>
        </select>
        <div class="card divide-y divide-gray-800 p-0">
          <details v-for="j in rows" :key="j.id" class="px-4 py-2 text-sm">
            <summary class="flex cursor-pointer flex-wrap items-baseline justify-between gap-2">
              <span><span :class="RUN_STATUS[j.status]">{{ extra.statuses?.[j.status] || j.status }}</span> · {{ j.type_label }} · <span class="text-gray-400">{{ runTarget(j) }}</span></span>
              <span class="text-xs text-gray-500">{{ runSummary(j) }}<template v-if="j.duration_s != null"> · {{ j.duration_s }} s</template> · {{ j.sensor?.name }} · {{ formatDate(j.created_at) }}</span>
            </summary>
            <div class="mt-2 space-y-1 text-xs text-gray-400">
              <div v-if="j.error" class="whitespace-pre-line text-red-400">{{ j.error }}</div>
              <div v-if="j.requested_by">{{ $t('Beauftragt von {requested_by}', { requested_by: j.requested_by }) }}</div>
              <div v-if="j.result?.scanner">{{ j.result.scanner }}<template v-if="j.result.command"> · <span class="font-mono">{{ j.result.command }}</span></template></div>
              <div v-for="(w, i) in j.result?.warnings || []" :key="i" class="text-yellow-400">{{ w }}</div>
              <div v-for="(msg, walk) in j.result?.errors || {}" :key="walk">{{ walk }}: {{ msg }}</div>
              <pre v-if="j.result" class="overflow-x-auto rounded bg-gray-950 p-2">{{ JSON.stringify(j.result, null, 2) }}</pre>
            </div>
          </details>
          <p v-if="!rows.length && !loading" class="px-4 py-3 text-sm text-gray-500">{{ $t('Noch keine Läufe.') }}</p>
        </div>
        <Pager :info="info" @page="load" />
      </template>
    </div>
  </div>
</template>
