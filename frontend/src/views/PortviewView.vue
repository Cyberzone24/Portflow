<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowDown, ArrowUp, Download, Search } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { formatSpeed, pageInfo, STATE_LABELS, useVlanDirectory, vlanColor } from '../utils/network'
import { useColumns } from '../utils/columns'
import CustomerTabs from '../components/CustomerTabs.vue'
import ColumnPicker from '../components/ColumnPicker.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const vlans = useVlanDirectory(props.id)
const route = useRoute()
const router = useRouter()

const rows = ref([])
const info = ref(null)
const summary = ref(null)
const locations = ref([])
const cableTypes = ref([])
const error = ref('')
const loading = ref(false)
const PER_PAGE = [50, 100, 500, 1000]
const filter = reactive({
  q: route.query.q || '', state: route.query.state || '', location_id: route.query.location_id || '',
  port_type: route.query.port_type || 'rj45', cable_type: route.query.cable_type || '',
  sort: route.query.sort || 'location', order: route.query.order || 'asc', grouped: route.query.grouped !== '0',
  per_page: Number(route.query.per_page) || 100, page: Number(route.query.page) || 1,
})
// #28: Standard nur RJ45-Netzwerkdosen; Glas, Kupfer allgemein oder alles zuschaltbar
const PORT_TYPES = { rj45: 'RJ45', copper: t('Kupfer (RJ45, Mgmt)'), fiber: t('Glasfaser'), all: t('Alle Porttypen') }
const STATE_DOT = { complete: 'bg-green-500', partial: 'bg-amber-500', unlinked: 'bg-gray-500' }
const STATE_CLASS = { complete: 'bg-green-900/60 text-green-300', partial: 'bg-amber-900/60 text-amber-300', unlinked: 'bg-gray-800 text-gray-400' }

// Spalten (#60): Dose fest, Rest zuschaltbar; sort = Sortierschlüssel des Servers
const columns = useColumns('portview', [
  { key: 'outlet', label: t('Raum / Dose'), fixed: true, sort: 'location' },
  { key: 'patchpanel', label: t('Patchpanel'), sort: 'patchpanel' },
  { key: 'switch', label: t('Switch'), sort: 'switch' },
  { key: 'vlan', label: 'VLAN', sort: 'vlan' },
  { key: 'speed', label: t('Speed / Status'), default: false },
  { key: 'end_device', label: t('Endgerät / Clients'), sort: 'end_device' },
  { key: 'state', label: t('Kette'), sort: 'state' },
])

// Gruppen: Zeilen mit gleichem Raum, Patchpanel oder Switch bekommen eine gemeinsame Überschrift
const GROUPS = { location: t('Raum'), patchpanel: t('Patchpanel'), switch: t('Switch') }
function groupOf(r) {
  if (filter.sort === 'location') return r.outlet?.device.location || r.patchpanel?.device.name || '–'
  if (filter.sort === 'patchpanel') return r.patchpanel?.device.name || t('ohne Patchpanel')
  if (filter.sort === 'switch') return r.switch?.device.name || t('ohne Switch')
  return null
}
const grouped = computed(() => {
  const out = []
  for (const r of rows.value) {
    const g = filter.grouped ? groupOf(r) : null
    if (!out.length || out.at(-1).group !== g) out.push({ group: g, rows: [] })
    out.at(-1).rows.push(r)
  }
  return out
})

function query() {
  return {
    q: filter.q || undefined, state: filter.state || undefined, location_id: filter.location_id || undefined,
    port_type: filter.port_type !== 'rj45' ? filter.port_type : undefined, cable_type: filter.cable_type || undefined,
    sort: filter.sort !== 'location' ? filter.sort : undefined, order: filter.order !== 'asc' ? filter.order : undefined,
  }
}
async function load() {
  error.value = ''
  loading.value = true
  const params = { ...query(), per_page: filter.per_page, page: filter.page > 1 ? filter.page : undefined }
  router.replace({ query: { ...params, per_page: filter.per_page !== 100 ? filter.per_page : undefined, grouped: filter.grouped ? undefined : '0' } })
  try {
    const { data } = await api.get(`/api/v1/customers/${props.id}/portview`, { params })
    rows.value = data.data
    info.value = pageInfo(data)
    summary.value = data.summary
    cableTypes.value = data.cable_types || []
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
function sortBy(key) {
  if (!key) return
  if (filter.sort === key) filter.order = filter.order === 'asc' ? 'desc' : 'asc'
  else Object.assign(filter, { sort: key, order: 'asc' })
}
const total = computed(() => (summary.value ? Object.values(summary.value).reduce((a, b) => a + b, 0) : null))

async function exportCsv() {
  try {
    const { data } = await api.get(`/api/v1/customers/${props.id}/portview`, { params: { ...query(), format: 'csv' }, responseType: 'blob' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(data)
    a.download = `portview-${new Date().toISOString().slice(0, 10)}.csv`
    a.click()
    URL.revokeObjectURL(a.href)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

let timer
watch(() => [filter.state, filter.location_id, filter.port_type, filter.cable_type, filter.sort, filter.order, filter.per_page], () => { filter.page = 1; load() })
watch(() => filter.grouped, load)
watch(() => filter.q, () => { clearTimeout(timer); timer = setTimeout(() => { filter.page = 1; load() }, 250) })

const vlanTitle = (sw) => [sw.vlan_source === 'expected' ? t('Soll (kein Ist gemeldet)') : t('Ist'), sw.vlan_mismatch ? t('weicht vom Soll ab') : null].filter(Boolean).join(', ')
const clientText = (c) => c.hostname || c.mac_address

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

      <!-- Zähler je Zustand, zugleich Filter -->
      <div v-if="summary" class="flex flex-wrap gap-2 text-sm">
        <button class="rounded-full border px-3 py-1" :class="!filter.state ? 'border-blue-500 text-white' : 'border-gray-800 text-gray-400 hover:text-white'" @click="filter.state = ''">{{ $t('Alle') }} <span class="text-gray-500">{{ total }}</span></button>
        <button v-for="(text, key) in STATE_LABELS" :key="key" class="rounded-full border px-3 py-1" :class="filter.state === key ? 'border-blue-500 text-white' : 'border-gray-800 text-gray-400 hover:text-white'" @click="filter.state = filter.state === key ? '' : key">
          <span class="mr-1 inline-block h-2 w-2 rounded-full" :class="STATE_DOT[key]" />{{ text }} <span class="text-gray-500">{{ summary[key] }}</span>
        </button>
      </div>

      <div class="flex flex-wrap gap-2">
        <div class="relative min-w-48 flex-1">
          <Search class="absolute left-3 top-2.5 h-4 w-4 text-gray-500" />
          <input v-model="filter.q" class="input pl-9" :placeholder="$t('Dose, Raum, Switch, Endgerät, MAC, IP, Hostname')" />
        </div>
        <select v-model="filter.location_id" class="input w-auto max-w-72">
          <option value="">{{ $t('Alle Orte') }}</option>
          <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.path }}</option>
        </select>
        <select v-model="filter.port_type" class="input w-auto" :title="$t('Porttyp der Dosen bzw. Patchpanel-Ports')">
          <option v-for="(text, key) in PORT_TYPES" :key="key" :value="key">{{ text }}</option>
        </select>
        <select v-model="filter.cable_type" class="input w-auto" :title="$t('Kabeltyp auf der Strecke')">
          <option value="">{{ $t('Alle Kabeltypen') }}</option>
          <option v-for="t in cableTypes" :key="t" :value="t">{{ t }}</option>
          <option value="-">{{ $t('Ohne Kabeltyp') }}</option>
        </select>
      </div>
      <div class="flex flex-wrap items-center gap-2 text-sm">
        <label class="flex items-center gap-2 text-gray-400">
          {{ $t('Sortieren') }}
          <select v-model="filter.sort" class="input w-auto py-1">
            <option v-for="c in columns.defs.filter((c) => c.sort)" :key="c.sort" :value="c.sort">{{ c.label }}</option>
          </select>
        </label>
        <button class="btn-secondary px-2 py-1" :title="filter.order === 'asc' ? $t('aufsteigend') : $t('absteigend')" :aria-label="filter.order === 'asc' ? $t('aufsteigend') : $t('absteigend')" @click="filter.order = filter.order === 'asc' ? 'desc' : 'asc'"><component :is="filter.order === 'asc' ? ArrowUp : ArrowDown" class="h-4 w-4" /></button>
        <label v-if="GROUPS[filter.sort]" class="flex items-center gap-2 text-gray-400"><input v-model="filter.grouped" type="checkbox" /> {{ $t('nach {p0} gruppieren', { p0: GROUPS[filter.sort] }) }}</label>
        <div class="ml-auto flex flex-wrap items-center gap-2">
          <select v-model.number="filter.per_page" class="input w-auto py-1" :title="$t('Einträge je Seite')"><option v-for="n in PER_PAGE" :key="n" :value="n">{{ $t('{n} je Seite', { n }) }}</option></select>
          <div class="hidden md:block"><ColumnPicker :columns="columns" /></div>
          <button class="btn-secondary" :title="$t('Gefilterte Liste als CSV (alle Seiten)')" @click="exportCsv"><Download class="h-4 w-4" /> {{ $t('CSV') }}</button>
        </div>
      </div>

      <!-- Mobil: eine Karte je Kette, Dose oben, darunter Patchfeld → Switch → Endgerät -->
      <div class="space-y-2 md:hidden" :class="loading && 'opacity-60'">
        <template v-for="(g, gi) in grouped" :key="'mg' + gi">
          <h3 v-if="g.group !== null" class="px-1 pt-2 text-xs font-semibold uppercase tracking-wide text-gray-500">{{ g.group }} <span class="font-normal">({{ g.rows.length }})</span></h3>
          <div v-for="(r, i) in g.rows" :key="'m' + gi + '-' + i" class="card space-y-1 p-3 text-sm">
            <div class="flex items-baseline justify-between gap-2">
              <RouterLink v-if="r.outlet" :to="{ name: 'device', params: { id: r.outlet.device.id }, query: { port: r.outlet.id } }" class="font-medium text-white">{{ r.outlet.name }}</RouterLink>
              <span v-else class="text-gray-500">{{ $t('ohne Dose') }}</span>
              <span class="shrink-0">
                <span class="rounded px-1.5 py-0.5 text-xs" :class="STATE_CLASS[r.state]">{{ STATE_LABELS[r.state] || r.state }}</span>
                <span v-if="r.planned_only" class="ml-1 rounded bg-amber-900/60 px-1.5 py-0.5 text-xs text-amber-300">{{ $t('geplant') }}</span>
              </span>
            </div>
            <div v-if="r.outlet?.device.location" class="text-xs text-gray-500">{{ r.outlet.device.location }}</div>
            <dl class="grid grid-cols-[6rem_1fr] gap-x-2 gap-y-1 pt-1">
              <template v-if="r.patchpanel">
                <dt class="text-xs text-gray-500">{{ $t('Patchpanel') }}</dt>
                <dd><RouterLink :to="{ name: 'device', params: { id: r.patchpanel.device.id }, query: { port: r.patchpanel.id } }" class="text-gray-200">{{ r.patchpanel.device.name }} · {{ r.patchpanel.name }}</RouterLink></dd>
              </template>
              <template v-if="r.switch">
                <dt class="text-xs text-gray-500">{{ $t('Switch') }}</dt>
                <dd>
                  <RouterLink :to="{ name: 'device', params: { id: r.switch.device.id }, query: { port: r.switch.id } }" class="text-gray-200">{{ r.switch.device.name }} · {{ r.switch.name }}</RouterLink>
                  <span v-if="r.switch.oper_status" class="ml-1 inline-block h-2 w-2 rounded-full" :class="r.switch.oper_status === 'up' ? 'bg-green-500' : 'bg-red-500/70'" />
                  <div v-if="r.switch.vlan || r.switch.tagged.length || r.switch.speed" class="mt-0.5 flex flex-wrap items-center gap-1 text-xs text-gray-400">
                    <span v-if="r.switch.vlan" class="rounded px-1.5 py-0.5 font-medium text-white" :style="{ background: vlanColor(r.switch.vlan, vlans) }">{{ r.switch.vlan }}</span>
                    <span v-if="r.switch.tagged.length">+ {{ r.switch.tagged.join(', ') }} t</span>
                    <span v-if="r.switch.speed">{{ formatSpeed(r.switch.speed) }}</span>
                  </div>
                </dd>
              </template>
              <template v-if="r.end_device || r.clients.length">
                <dt class="text-xs text-gray-500">{{ $t('Endgerät') }}</dt>
                <dd>
                  <RouterLink v-if="r.end_device" :to="{ name: 'device', params: { id: r.end_device.device.id } }" class="text-gray-200">{{ r.end_device.device.name }}</RouterLink>
                  <div v-for="c in r.end_device ? [] : r.clients" :key="c.mac_address" class="text-gray-300">{{ clientText(c) }}</div>
                  <div class="text-xs text-gray-500">{{ [r.end_device?.mac_address || r.clients[0]?.mac_address, r.end_device?.ip || r.clients[0]?.ip].filter(Boolean).join(' · ') }}</div>
                </dd>
              </template>
              <template v-if="r.cable_types?.length">
                <dt class="text-xs text-gray-500">{{ $t('Kabel') }}</dt>
                <dd class="text-xs text-gray-400">{{ r.cable_types.join(', ') }}</dd>
              </template>
            </dl>
          </div>
        </template>
        <p v-if="!rows.length && !loading" class="py-6 text-center text-sm text-gray-500">{{ $t('Keine Ketten gefunden.') }}</p>
      </div>

      <div class="card hidden overflow-x-auto p-0 md:block" :class="loading && 'opacity-60'">
        <table class="w-full text-sm">
          <thead class="table-head">
            <tr>
              <th v-for="c in columns.defs.filter((c) => columns.show(c.key))" :key="c.key" class="px-3 py-2">
                <button v-if="c.sort" class="inline-flex items-center gap-1 uppercase hover:text-white" :class="filter.sort === c.sort && 'text-white'" @click="sortBy(c.sort)">
                  {{ c.label }}<component :is="filter.order === 'asc' ? ArrowUp : ArrowDown" v-if="filter.sort === c.sort" class="h-3 w-3" />
                </button>
                <template v-else>{{ c.label }}</template>
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-800">
            <template v-for="(g, gi) in grouped" :key="'g' + gi">
              <tr v-if="g.group !== null" class="bg-gray-900/70">
                <td :colspan="columns.count.value" class="px-3 py-1.5 text-xs font-semibold text-gray-300">{{ g.group }} <span class="font-normal text-gray-500">({{ g.rows.length }})</span></td>
              </tr>
              <tr v-for="(r, i) in g.rows" :key="gi + '-' + i" class="align-top">
                <td class="px-3 py-2">
                  <template v-if="r.outlet">
                    <RouterLink :to="{ name: 'device', params: { id: r.outlet.device.id }, query: { port: r.outlet.id } }" class="font-medium hover:text-blue-400">{{ r.outlet.name }}</RouterLink>
                    <div v-if="!(filter.grouped && filter.sort === 'location')" class="text-xs text-gray-500">{{ r.outlet.device.location }}</div>
                  </template>
                  <span v-else class="text-gray-600">–</span>
                </td>
                <td v-if="columns.show('patchpanel')" class="px-3 py-2">
                  <RouterLink v-if="r.patchpanel" :to="{ name: 'device', params: { id: r.patchpanel.device.id }, query: { port: r.patchpanel.id } }" class="hover:text-blue-400">{{ r.patchpanel.device.name }} · {{ r.patchpanel.name }}</RouterLink>
                  <span v-else class="text-gray-600">–</span>
                </td>
                <td v-if="columns.show('switch')" class="px-3 py-2">
                  <template v-if="r.switch">
                    <RouterLink :to="{ name: 'device', params: { id: r.switch.device.id }, query: { port: r.switch.id } }" class="hover:text-blue-400">{{ r.switch.device.name }} · {{ r.switch.name }}</RouterLink>
                    <span v-if="r.switch.oper_status" class="ml-1.5 inline-block h-2 w-2 rounded-full" :class="r.switch.oper_status === 'up' ? 'bg-green-500' : 'bg-red-500/70'" :title="r.switch.oper_status" />
                  </template>
                  <span v-else class="text-gray-600">–</span>
                </td>
                <td v-if="columns.show('vlan')" class="whitespace-nowrap px-3 py-2">
                  <template v-if="r.switch?.vlan || r.switch?.tagged?.length">
                    <span v-if="r.switch.vlan" class="rounded px-1.5 py-0.5 text-xs font-medium text-white" :class="r.switch.vlan_source === 'expected' && 'opacity-60'" :style="{ background: vlanColor(r.switch.vlan, vlans) }" :title="$t('{name} untagged · {detail}', { name: vlans[r.switch.vlan]?.name || 'VLAN ' + r.switch.vlan, detail: vlanTitle(r.switch) })">{{ r.switch.vlan }}</span>
                    <span v-if="r.switch.tagged.length" class="ml-1 text-xs text-gray-400" :title="$t('tagged · {detail}', { detail: vlanTitle(r.switch) })">+{{ r.switch.tagged.length > 4 ? `${r.switch.tagged.length} VLANs` : r.switch.tagged.join(',') }} t</span>
                    <span v-if="r.switch.vlan_mismatch" class="ml-1 text-xs text-amber-400" :title="$t('Ist weicht vom Soll ab')">{{ $t('≠ Soll') }}</span>
                  </template>
                  <span v-else class="text-gray-600">–</span>
                </td>
                <td v-if="columns.show('speed')" class="whitespace-nowrap px-3 py-2 text-gray-400">
                  <template v-if="r.switch?.speed || r.switch?.oper_status">
                    {{ r.switch.speed ? formatSpeed(r.switch.speed) : '' }} <span class="text-xs text-gray-500">{{ r.switch.admin_status === 'down' ? $t('deaktiviert') : r.switch.oper_status }}</span>
                    <span v-if="r.switch.poe_power_w" class="ml-1 text-xs text-amber-400">{{ r.switch.poe_power_w }} W</span>
                  </template>
                  <span v-else class="text-gray-600">–</span>
                </td>
                <td v-if="columns.show('end_device')" class="px-3 py-2">
                  <template v-if="r.end_device">
                    <RouterLink :to="{ name: 'device', params: { id: r.end_device.device.id } }" class="hover:text-blue-400">{{ r.end_device.device.name }}</RouterLink>
                    <div class="text-xs text-gray-500">{{ [r.end_device.mac_address, r.end_device.ip].filter(Boolean).join(' · ') }}</div>
                  </template>
                  <template v-else-if="r.clients.length">
                    <div class="text-gray-300" :title="r.clients.map((c) => [c.hostname, c.mac_address, c.ip].filter(Boolean).join(' · ')).join('\n')">
                      {{ clientText(r.clients[0]) }}<span v-if="r.clients_count > 1" class="text-xs text-gray-500"> +{{ r.clients_count - 1 }}</span>
                      <span class="ml-1 rounded bg-gray-800 px-1 text-xs text-gray-400" :title="$t('am Switch-Port gesehen, nicht dokumentiert')">{{ $t('Ist') }}</span>
                    </div>
                    <div class="text-xs text-gray-500">{{ [r.clients[0].hostname ? r.clients[0].mac_address : null, r.clients[0].ip].filter(Boolean).join(' · ') }}</div>
                  </template>
                  <span v-else class="text-gray-600">–</span>
                </td>
                <td v-if="columns.show('state')" class="whitespace-nowrap px-3 py-2">
                  <span class="rounded px-1.5 py-0.5 text-xs" :class="STATE_CLASS[r.state]">{{ STATE_LABELS[r.state] || r.state }}</span>
                  <span v-if="r.planned_only" class="ml-1 rounded bg-amber-900/60 px-1.5 py-0.5 text-xs text-amber-300">{{ $t('geplant') }}</span>
                  <div v-if="r.cable_types?.length" class="text-xs text-gray-500">{{ r.cable_types.join(', ') }}</div>
                </td>
              </tr>
            </template>
            <tr v-if="!rows.length && !loading"><td :colspan="columns.count.value" class="px-3 py-3 text-gray-500">{{ $t('Keine Ketten gefunden.') }}</td></tr>
          </tbody>
        </table>
      </div>
      <Pager :info="info" @page="(p) => { filter.page = p; load() }" />
    </div>
  </div>
</template>
