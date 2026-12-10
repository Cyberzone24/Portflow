<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Inbox, Plus, Search } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import { SOURCE_LABELS, formatDate, label, pageInfo, useNetworkMeta } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'
import ColumnPicker from '../components/ColumnPicker.vue'
import { useColumns } from '../utils/columns'
import RackElevation from '../components/RackElevation.vue'
import CustomFieldInputs from '../components/CustomFieldInputs.vue'
import { customForm, customPayload, fieldsFor, formatCustom } from '../utils/customFields'
import { useExpert } from '../utils/expert'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const meta = useNetworkMeta()

const devices = ref([])
const locations = ref([])
const info = ref(null)
const error = ref('')
const form = ref(null)
const canEdit = computed(() => auth.can('network.write'))
const customFields = computed(() => fieldsFor(props.id, 'device'))
const expert = useExpert()
const columns = useColumns('devices', () => [
  { key: 'name', label: t('Name'), fixed: true },
  { key: 'type', label: t('Typ') },
  { key: 'location', label: t('Ort') },
  { key: 'manufacturer', label: t('Hersteller'), default: false },
  { key: 'serial', label: t('Seriennummer'), default: false },
  { key: 'mgmt_ip', label: t('Management-IP'), default: false },
  { key: 'mac', label: 'MAC', default: false },
  { key: 'firmware', label: t('Firmware'), default: false },
  { key: 'ports', label: t('Ports') },
  { key: 'source', label: t('Quelle') },
  { key: 'last_observed', label: t('Zuletzt gesehen') },
  // Expertenmodus (#39): technische Spalten, anfangs ausgeblendet
  ...(expert.value
    ? [
        { key: 'id', label: 'ID', default: false },
        { key: 'external_id', label: t('Externe ID'), default: false },
        { key: 'updated', label: t('Geändert'), default: false },
      ]
    : []),
  // Eigene Felder (#59): „In der Liste zeigen“ = anfangs sichtbar
  ...customFields.value.map((f) => ({ key: `cf:${f.key}`, label: f.label, default: f.show_in_list, field: f })),
])

const filter = reactive({
  search: route.query.search || '',
  type: route.query.type || '',
  location_id: route.query.location_id || '',
  unplaced: route.query.unplaced === '1',
  page: Number(route.query.page) || 1,
})

async function load() {
  error.value = ''
  const query = { search: filter.search || undefined, type: filter.type || undefined, location_id: filter.location_id || undefined, unplaced: filter.unplaced ? 1 : undefined, page: filter.page > 1 ? filter.page : undefined }
  router.replace({ query })
  try {
    const { data } = await api.get(`/api/v1/customers/${props.id}/devices`, { params: { ...query, per_page: 50 } })
    devices.value = data.data
    info.value = pageInfo(data)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

let timer
watch(() => [filter.type, filter.location_id, filter.unplaced], () => { filter.page = 1; load() })
watch(() => filter.search, () => { clearTimeout(timer); timer = setTimeout(() => { filter.page = 1; load() }, 250) })

const templates = ref([])
function create() {
  form.value = { name: '', type: 'switch', template_id: '', location_id: filter.location_id || null, rack_position: null, rack_units: 1, model: '', mac_address: '', groups: presetFor('switch'), custom: customForm(customFields.value, {}) }
  api.get('/api/v1/device-templates').then(({ data }) => (templates.value = data.data)).catch(() => {})
}
// Standardports je Typ kommen vom Server (network.default_ports)
function presetFor(type) {
  return (meta.value?.default_ports?.[type] || []).map((g) => ({ count: g.count, prefix: g.prefix ?? '', start: g.start ?? 1, pad: g.pad ?? 0, type: g.type || 'rj45' }))
}
const template = computed(() => templates.value.find((t) => t.id === form.value?.template_id))
// Ort ist ein Rack → 2D-Rack zum Auswählen der HE (#57)
const formRack = computed(() => locations.value.find((l) => l.id === form.value?.location_id && l.type === 'rack') || null)
watch(() => form.value?.type, (t, old) => { if (form.value && old && t !== old && !template.value) form.value.groups = presetFor(t) })
watch(template, (t) => {
  if (!t || !form.value) return
  Object.assign(form.value, { type: t.type, model: t.model || '', rack_units: t.rack_units || form.value.rack_units })
})

async function save() {
  const f = form.value
  try {
    const { data } = await api.post(`/api/v1/customers/${props.id}/devices`, {
      name: f.name, type: f.type, location_id: f.location_id || null, model: f.model || null, mac_address: f.mac_address || null,
      rack_position: f.rack_position || null, rack_units: f.rack_position ? f.rack_units || 1 : null,
      template_id: f.template_id || null,
      custom: customFields.value.length ? customPayload(customFields.value, f.custom) : undefined,
      // Mit Vorlage kommen die Ports aus der Vorlage
      port_groups: f.template_id ? undefined : f.groups.filter((g) => g.count > 0),
    })
    form.value = null
    router.push({ name: 'device', params: { id: data.data.id } })
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(async () => {
  load()
  try {
    locations.value = (await api.get(`/api/v1/customers/${props.id}/locations`)).data.data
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
      <div class="flex flex-wrap items-center gap-2">
        <div class="relative min-w-48 flex-1">
          <Search class="absolute left-3 top-2.5 h-4 w-4 text-gray-500" />
          <input v-model="filter.search" class="input pl-9" :placeholder="$t('Name, Modell, Seriennummer, MAC, IP, eigene Felder')" />
        </div>
        <select v-model="filter.type" class="input w-auto">
          <option value="">{{ $t('Alle Typen') }}</option>
          <option v-for="(text, key) in meta?.device_types" :key="key" :value="key">{{ text }}</option>
        </select>
        <select v-model="filter.location_id" class="input w-auto max-w-72">
          <option value="">{{ $t('Alle Orte') }}</option>
          <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.path }}</option>
        </select>
        <button class="btn-secondary" :class="filter.unplaced && 'border-blue-500 text-white'" :title="$t('Geräte ohne Ort, z. B. neu aus UniFi')" @click="filter.unplaced = !filter.unplaced">
          <Inbox class="h-4 w-4" /> {{ $t('Eingangskorb') }}
        </button>
        <div class="hidden md:block"><ColumnPicker :columns="columns" /></div>
        <button v-if="canEdit" class="btn-primary" @click="create"><Plus class="h-4 w-4" /> {{ $t('Gerät') }}</button>
      </div>

      <form v-if="form" class="card flex flex-col gap-4 lg:flex-row" @submit.prevent="save">
        <div class="min-w-0 flex-1 space-y-3">
          <div v-if="templates.length" class="md:w-1/2">
            <label class="label">{{ $t('Vorlage') }}</label>
            <select v-model="form.template_id" class="input">
              <option value="">{{ $t('– ohne Vorlage –') }}</option>
              <option v-for="t in templates" :key="t.id" :value="t.id">{{ $t('{name} ({p1}, {ports_count} Ports)', { name: t.name, p1: meta?.device_types?.[t.type] || t.type, ports_count: t.ports_count }) }}</option>
            </select>
          </div>
          <div class="grid gap-3 md:grid-cols-4">
            <div><label class="label">{{ $t('Name') }}</label><input v-model="form.name" class="input" required :placeholder="$t('z. B. SW-EG-01')" /></div>
            <div>
              <label class="label">{{ $t('Typ') }}</label>
              <select v-model="form.type" class="input"><option v-for="(text, key) in meta?.device_types" :key="key" :value="key">{{ text }}</option></select>
            </div>
            <div class="md:col-span-2">
              <label class="label">{{ $t('Ort') }}</label>
              <select v-model="form.location_id" class="input">
                <option :value="null">{{ $t('– ohne Ort –') }}</option>
                <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.path }}</option>
              </select>
            </div>
            <div><label class="label">{{ $t('Modell') }}</label><input v-model="form.model" class="input" /></div>
            <div><label class="label">{{ $t('MAC') }}</label><input v-model="form.mac_address" class="input" :placeholder="$t('optional')" /></div>
            <div><label class="label">{{ $t('Rack: unterste HE') }}</label><input v-model.number="form.rack_position" type="number" min="1" max="60" class="input" /></div>
            <div><label class="label">{{ $t('Höhe (HE)') }}</label><input v-model.number="form.rack_units" type="number" min="1" max="60" class="input" /></div>
            <CustomFieldInputs :fields="customFields" :values="form.custom" />
          </div>
          <p v-if="template" class="text-sm text-gray-400">{{ $t('Ports aus der Vorlage: {p0}{p1}', { p0: template.ports.map((p) => p.name).slice(0, 6).join(', '), p1: template.ports_count > 6 ? ` … (${template.ports_count})` : '' }) }}</p>
          <div v-else>
            <label class="label">{{ $t('Ports') }}</label>
            <div v-for="(g, i) in form.groups" :key="i" class="mb-2 flex flex-wrap items-center gap-2 text-sm">
              <input v-model.number="g.count" type="number" min="0" max="512" class="input w-20" :title="$t('Anzahl')" />
              <span class="text-gray-500">{{ $t('× Präfix') }}</span><input v-model="g.prefix" class="input w-32" :placeholder="$t('z. B. 1.4/G.')" />
              <span class="text-gray-500">{{ $t('ab') }}</span><input v-model.number="g.start" type="number" min="0" class="input w-20" />
              <span class="text-gray-500">{{ $t('Stellen') }}</span><input v-model.number="g.pad" type="number" min="0" max="4" class="input w-16" />
              <select v-model="g.type" class="input w-auto"><option v-for="(text, key) in meta?.port_types" :key="key" :value="key">{{ text }}</option></select>
              <span class="text-xs text-gray-500">→ {{ g.prefix }}{{ String(g.start).padStart(g.pad || 0, '0') }} …</span>
              <button type="button" class="text-xs text-gray-500 hover:text-red-400" @click="form.groups.splice(i, 1)">{{ $t('entfernen') }}</button>
            </div>
            <button type="button" class="text-sm text-blue-400 hover:text-blue-300" @click="form.groups.push({ count: 2, prefix: 'SFP ', start: 1, pad: 0, type: 'sfp' })">{{ $t('+ weitere Portgruppe (z. B. SFP)') }}</button>
          </div>
          <div class="flex justify-end gap-2">
            <button type="button" class="btn-secondary" @click="form = null">{{ $t('Abbrechen') }}</button>
            <button class="btn-primary">{{ $t('Anlegen') }}</button>
          </div>
        </div>
        <div v-if="formRack" class="shrink-0 lg:w-80">
          <RackElevation :rack-id="formRack.id" :units="form.rack_units || 1" :position="form.rack_position" :device-name="form.name" compact @pick="(u) => (form.rack_position = u)" />
        </div>
      </form>

      <!-- Mobil: Karten statt Tabelle; eigene Felder mit „In der Liste zeigen“ unten in der Karte -->
      <div class="space-y-2 md:hidden">
        <RouterLink v-for="d in devices" :key="d.id" :to="{ name: 'device', params: { id: d.id } }" class="card block p-3 active:bg-gray-900">
          <div class="flex items-baseline justify-between gap-2">
            <span class="min-w-0 truncate font-medium text-white">{{ d.name }}</span>
            <span class="shrink-0 text-xs text-gray-500">{{ label(meta?.device_types, d.type) }}</span>
          </div>
          <div class="mt-1 text-xs text-gray-400">{{ d.location?.path || $t('– ohne Ort –') }}<template v-if="d.rack_position"> {{ $t('· HE {rack_position}', { rack_position: d.rack_position }) }}</template></div>
          <div class="mt-1 flex flex-wrap gap-x-3 text-xs text-gray-500">
            <span v-if="d.model">{{ d.model }}</span>
            <span v-if="d.mgmt_ip" class="font-mono">{{ d.mgmt_ip }}</span>
            <span>{{ $t('{ports_count} Ports', { ports_count: d.ports_count }) }}</span>
            <template v-for="f in customFields.filter((f) => f.show_in_list)" :key="f.key">
              <span v-if="formatCustom(f, d.custom?.[f.key]) !== null">{{ f.label }}: {{ formatCustom(f, d.custom[f.key]) }}</span>
            </template>
          </div>
        </RouterLink>
        <p v-if="!devices.length" class="py-6 text-center text-sm text-gray-500">{{ $t('Keine Geräte.') }}</p>
      </div>

      <div class="card hidden overflow-x-auto p-0 md:block">
        <table class="w-full text-sm">
          <thead class="table-head">
            <tr><th v-for="c in columns.defs.filter((c) => columns.show(c.key))" :key="c.key" class="px-4 py-2">{{ c.label }}</th></tr>
          </thead>
          <tbody class="divide-y divide-gray-800">
            <tr v-for="d in devices" :key="d.id" class="cursor-pointer hover:bg-gray-900/50" @click="router.push({ name: 'device', params: { id: d.id } })">
              <td class="px-4 py-2 font-medium">{{ d.name }}<div v-if="d.model" class="text-xs font-normal text-gray-500">{{ d.model }}</div></td>
              <td v-if="columns.show('type')" class="px-4 py-2 text-gray-400">{{ label(meta?.device_types, d.type) }}</td>
              <td v-if="columns.show('location')" class="px-4 py-2 text-gray-400">{{ d.location?.path || $t('– ohne Ort –') }}<span v-if="d.rack_position" class="text-xs"> {{ $t('· HE {rack_position}', { rack_position: d.rack_position }) }}</span></td>
              <td v-if="columns.show('manufacturer')" class="px-4 py-2 text-gray-400">{{ d.manufacturer || '–' }}</td>
              <td v-if="columns.show('serial')" class="px-4 py-2 font-mono text-xs text-gray-400">{{ d.serial || '–' }}</td>
              <td v-if="columns.show('mgmt_ip')" class="px-4 py-2 font-mono text-xs text-gray-400">{{ d.mgmt_ip || '–' }}</td>
              <td v-if="columns.show('mac')" class="px-4 py-2 font-mono text-xs text-gray-400">{{ d.mac_address || '–' }}</td>
              <td v-if="columns.show('firmware')" class="px-4 py-2 text-gray-400">{{ d.firmware || '–' }}</td>
              <td v-if="columns.show('ports')" class="px-4 py-2 text-gray-400">{{ d.ports_count }}</td>
              <td v-if="columns.show('source')" class="px-4 py-2 text-gray-400">{{ label(SOURCE_LABELS, d.source) }}</td>
              <td v-if="columns.show('last_observed')" class="px-4 py-2 text-gray-400">{{ formatDate(d.last_observed_at) }}</td>
              <td v-if="columns.show('id')" class="select-all px-4 py-2 font-mono text-xs text-gray-400" @click.stop>{{ d.id }}</td>
              <td v-if="columns.show('external_id')" class="px-4 py-2 font-mono text-xs text-gray-400">{{ d.external_id || '–' }}</td>
              <td v-if="columns.show('updated')" class="px-4 py-2 text-gray-400">{{ formatDate(d.updated_at) }}</td>
              <template v-for="c in columns.defs.filter((c) => c.field && columns.show(c.key))" :key="c.key">
                <td class="px-4 py-2 text-gray-400">{{ formatCustom(c.field, d.custom?.[c.field.key]) ?? '–' }}</td>
              </template>
            </tr>
            <tr v-if="!devices.length"><td :colspan="columns.count.value" class="px-4 py-3 text-gray-500">{{ $t('Keine Geräte.') }}</td></tr>
          </tbody>
        </table>
      </div>
      <Pager :info="info" @page="(p) => { filter.page = p; load() }" />
    </div>
  </div>
</template>
