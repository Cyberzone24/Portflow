<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, Cable, ChevronDown, ChevronRight, Copy, Pencil, Plus, Terminal, Trash2, TriangleAlert, Unplug, Zap } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { SOURCE_LABELS, formatDate, formatSpeed, formatVlans, label, useNetworkMeta } from '../utils/network'
import ErrorBox from '../components/ErrorBox.vue'
import TracePanel from '../components/TracePanel.vue'
import DeviceAutomation from '../components/DeviceAutomation.vue'
import DeviceConfigs from '../components/DeviceConfigs.vue'
import ConnectPanel from '../components/ConnectPanel.vue'
import AttachmentsPanel from '../components/AttachmentsPanel.vue'
import PortFaceplate from '../components/PortFaceplate.vue'
import RackElevation from '../components/RackElevation.vue'
import { useAuthStore } from '../stores/auth'
import CustomFieldInputs from '../components/CustomFieldInputs.vue'
import CustomFieldValues from '../components/CustomFieldValues.vue'
import { customForm, customPayload, fieldsFor } from '../utils/customFields'
import ExpertDetails from '../components/ExpertDetails.vue'
import { useExpert } from '../utils/expert'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const route = useRoute()
const router = useRouter()
const meta = useNetworkMeta()

const device = ref(null)
const locations = ref([])
const error = ref('')
const warnings = ref([])
const editForm = ref(null)
const open = ref(route.query.port || null)
const portForm = ref(null)
const newPort = ref(null)
const automation = ref(null)
const connecting = ref(null)
const reloads = ref(0)
const notice = ref('')
const auth = useAuthStore()
const expert = useExpert()
// Rohdaten ohne die (große) Portliste; jeder Port hat seine eigenen im aufgeklappten Bereich
const deviceRaw = computed(() => device.value && Object.fromEntries(Object.entries(device.value).filter(([k]) => k !== 'ports')))
const portIds = (port) => [
  [t('Port-ID'), port.id],
  [t('Extern (ifIndex/UniFi)'), port.observed.external_id],
  [t('Ist-Name'), port.observed.name],
  [t('Zuletzt beobachtet'), port.observed.observed_at && formatDate(port.observed.observed_at)],
  [t('Zuletzt aktiv'), port.observed.last_active_on],
  [t('Sortierung'), port.sort],
]

const canEdit = computed(() => device.value?.can?.update)
const deviceFields = computed(() => fieldsFor(device.value?.customer_id, 'device'))
const portFields = computed(() => fieldsFor(device.value?.customer_id, 'port'))
const cableFields = computed(() => fieldsFor(device.value?.customer_id, 'connection'))
const isPassthrough = computed(() => meta.value?.passthrough_types?.includes(device.value?.type))

async function load() {
  error.value = ''
  try {
    device.value = (await api.get(`/api/v1/devices/${props.id}`)).data.data
    if (!locations.value.length) locations.value = (await api.get(`/api/v1/customers/${device.value.customer_id}/locations`)).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
watch(() => props.id, () => { open.value = route.query.port || null; load() })

const sameVlans = (a, b) => formatVlans(a) === formatVlans(b)
function vlanState(port) {
  const exp = port.expected.vlans || []
  const obs = port.observed.vlans || []
  if (!exp.length || !obs.length) return ''
  return sameVlans(exp, obs) ? 'text-green-400' : 'text-amber-400'
}
function operClass(port) {
  if (port.observed.admin_status === 'down') return 'bg-gray-600'
  return { up: 'bg-green-500', down: 'bg-red-500/70' }[port.observed.oper_status] || 'bg-gray-800 ring-1 ring-gray-700'
}
function operTitle(port) {
  if (!port.observed.observed_at) return 'nie beobachtet'
  return `${port.observed.oper_status || '?'} (admin ${port.observed.admin_status || '?'}) · ${formatDate(port.observed.observed_at)}`
}

function toggle(port) {
  open.value = open.value === port.id ? null : port.id
  portForm.value = null
}
// Klick in der Frontansicht: Port aufklappen und hinscrollen
function selectPort(port) {
  open.value = port.id
  portForm.value = null
  nextTick(() => document.getElementById(`port-${port.id}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
}
const editRack = computed(() => locations.value.find((l) => l.id === editForm.value?.location_id && l.type === 'rack') || null)

// --- Gerät bearbeiten
const EDIT_FIELDS = ['name', 'type', 'status', 'location_id', 'rack_position', 'rack_units', 'weight_kg', 'power_w', 'phase', 'manufacturer', 'model', 'serial', 'asset_tag', 'mac_address', 'mgmt_ip', 'firmware', 'stack_group', 'stack_unit', 'description']
function edit() {
  editForm.value = { ...Object.fromEntries(EDIT_FIELDS.map((k) => [k, device.value[k]])), custom: customForm(deviceFields.value, device.value.custom) }
}
async function saveDevice() {
  const { custom, ...fields } = editForm.value
  const payload = Object.fromEntries(Object.entries(fields).map(([k, v]) => [k, v === '' ? null : v]))
  if (deviceFields.value.length) payload.custom = customPayload(deviceFields.value, custom)
  try {
    const { data } = await api.patch(`/api/v1/devices/${props.id}`, payload)
    warnings.value = data.warnings || []
    editForm.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function removeDevice() {
  if (!confirm(t('„{name}“ mit allen Ports und Kabeln löschen?', { name: device.value.name }))) return
  try {
    await api.delete(`/api/v1/devices/${props.id}`)
    router.push({ name: 'customer-devices', params: { id: device.value.customer_id } })
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// --- Port (Soll) bearbeiten
function parseVlans(text) {
  return String(text || '')
    .split(/[\s,;]+/)
    .filter(Boolean)
    .map((t) => ({ vlan: parseInt(t, 10), tagged: /t$/i.test(t) }))
    .filter((v) => v.vlan >= 1 && v.vlan <= 4094)
}
function editPort(port) {
  portForm.value = {
    id: port.id, name: port.name, status: port.status, type: port.type, poe: port.poe, coupling: port.coupling, description: port.description || '',
    expected_speed: port.expected.speed, expected_ip: port.expected.ip || '', expected_hostname: port.expected.hostname || '',
    vlans: (port.expected.vlans || []).map((v) => `${v.vlan}${v.tagged ? 't' : 'u'}`).join(' '),
    custom: customForm(portFields.value, port.custom),
  }
}
function adoptObserved(port) {
  portForm.value.vlans = (port.observed.vlans || []).map((v) => `${v.vlan}${v.tagged ? 't' : 'u'}`).join(' ')
  if (port.observed.speed) portForm.value.expected_speed = port.observed.speed
}
async function savePort() {
  const f = portForm.value
  try {
    await api.patch(`/api/v1/ports/${f.id}`, {
      name: f.name, status: f.status, type: f.type, poe: f.poe, coupling: f.coupling, description: f.description || null,
      expected_speed: f.expected_speed || null, expected_ip: f.expected_ip || null, expected_hostname: f.expected_hostname || null,
      expected_vlans: parseVlans(f.vlans),
      custom: portFields.value.length ? customPayload(portFields.value, f.custom) : undefined,
    })
    portForm.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
// --- PoE-Neustart (#14): Port mit PoE laut Doku oder Ist
const hasPoe = (port) => port.poe || port.observed.poe_power_w > 0 || !!port.observed.poe_status
async function poeCycle(port) {
  if (await automation.value.poeCycle(port)) notice.value = t('PoE-Neustart für {name} übergeben, Ergebnis unter „SSH-Automation“.', { name: port.name })
}

// --- Kabel (Bezeichnung, Typ, Länge, eigene Felder) bearbeiten
const cableForm = ref(null)
function editCable(l) {
  cableForm.value = { id: l.connection_id, cable_name: l.cable_name || '', cable_type: l.cable_type || '', length_m: l.length_m, custom: customForm(cableFields.value, l.custom) }
}
async function saveCable() {
  const f = cableForm.value
  try {
    await api.patch(`/api/v1/connections/${f.id}`, {
      cable_name: f.cable_name || null, cable_type: f.cable_type || null, length_m: f.length_m === '' ? null : f.length_m,
      custom: cableFields.value.length ? customPayload(cableFields.value, f.custom) : undefined,
    })
    cableForm.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function removePort(port) {
  if (!confirm(t('Port „{name}“ mit seinen Kabeln löschen?', { name: port.name }))) return
  try {
    await api.delete(`/api/v1/ports/${port.id}`)
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function addPort() {
  try {
    await api.post(`/api/v1/devices/${props.id}/ports`, { name: newPort.value.name, type: newPort.value.type })
    newPort.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// --- Kabel
async function removeLink(link) {
  if (!confirm(t('Verbindung zu {p0} entfernen?', { p0: link.peer ? `${link.peer.device_name} · ${link.peer.port_name}` : 'offenem Kabelende' }))) return
  try {
    await api.delete(`/api/v1/connections/${link.connection_id}`)
    reloads.value++
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
function connected() {
  connecting.value = null
  reloads.value++
  load()
}

// --- Vorlage
async function saveAsTemplate() {
  const d = device.value
  const name = prompt(t('Name der Vorlage'), [d.manufacturer, d.model].filter(Boolean).join(' ') || d.name)
  if (!name) return
  try {
    await api.post(`/api/v1/devices/${props.id}/template`, { name })
    notice.value = t('Vorlage „{name}“ gespeichert ({length} Ports).', { name, length: d.ports.length })
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <RouterLink v-if="device" :to="{ name: 'customer-devices', params: { id: device.customer_id } }" class="inline-flex items-center gap-1 text-sm text-gray-400 hover:text-white">
      <ArrowLeft class="h-4 w-4" /> {{ $t('Geräte') }}
    </RouterLink>
    <ErrorBox :message="error" />
    <p v-if="notice" class="mb-3 text-sm text-green-400">{{ notice }}</p>
    <p v-for="w in warnings" :key="w" class="flex items-center gap-2 text-sm text-amber-400"><TriangleAlert class="h-4 w-4" /> {{ w }}</p>

    <template v-if="device">
      <div class="card flex flex-wrap items-start justify-between gap-4">
        <div class="space-y-1">
          <div class="text-sm text-gray-500">{{ label(meta?.device_types, device.type) }} · {{ label(meta?.statuses, device.status) }}</div>
          <h1 class="text-2xl font-semibold">{{ device.name }}</h1>
          <div class="text-sm text-gray-400">
            {{ device.location?.path || $t('ohne Ort (Eingangskorb)') }}<template v-if="device.rack_position"> {{ $t('· HE {rack_position}', { rack_position: device.rack_position }) }}<template v-if="device.rack_units > 1">–{{ device.rack_position + device.rack_units - 1 }}</template></template>
          </div>
          <dl class="mt-2 grid grid-cols-2 gap-x-6 gap-y-1 text-sm md:grid-cols-4">
            <template v-for="[k, v] in [[$t('Hersteller'), device.manufacturer], [$t('Modell'), device.model], [$t('Seriennummer'), device.serial], [$t('Inventar'), device.asset_tag], ['MAC', device.mac_address], [$t('Management-IP'), device.mgmt_ip], [$t('Firmware'), device.firmware], [$t('Quelle'), label(SOURCE_LABELS, device.source)], [$t('Zuletzt gesehen'), formatDate(device.last_observed_at)], [$t('Stack'), device.stack_group ? `${device.stack_group} / ${device.stack_unit || '?'}` : null], [$t('Leistung'), device.power_w ? `${device.power_w} W${device.phase ? ` · ${device.phase}` : ''}` : device.phase], [$t('Gewicht'), device.weight_kg ? `${device.weight_kg} kg` : null]]" :key="k">
              <div v-if="v"><dt class="text-xs text-gray-500">{{ k }}</dt><dd class="text-gray-200">{{ v }}</dd></div>
            </template>
            <CustomFieldValues :fields="deviceFields" :values="device.custom" />
          </dl>
          <p v-if="device.description" class="whitespace-pre-line pt-2 text-sm text-gray-400">{{ device.description }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
          <RouterLink :to="{ name: 'customer-drift', params: { id: device.customer_id }, query: { device_id: device.id } }" class="btn-secondary">{{ $t('Abweichungen') }}</RouterLink>
          <button v-if="auth.can('network.write')" class="btn-secondary" :title="$t('Typ, Modell und Ports als Vorlage für neue Geräte speichern')" @click="saveAsTemplate"><Copy class="h-4 w-4" /> {{ $t('Als Vorlage') }}</button>
          <button v-if="canEdit" class="btn-secondary" @click="edit"><Pencil class="h-4 w-4" /> {{ $t('Bearbeiten') }}</button>
          <button v-if="canEdit" class="btn-danger" :title="$t('Gerät löschen')" :aria-label="$t('Gerät löschen')" @click="removeDevice"><Trash2 class="h-4 w-4" /></button>
        </div>
      </div>

      <ExpertDetails
        v-if="expert"
        :ids="[[$t('Geräte-ID'), device.id], [$t('Kunden-ID'), device.customer_id], [$t('Standort-ID'), device.site_id], [$t('Ort-ID'), device.location_id], [$t('Soll-Ort-ID'), device.expected_location_id], [$t('Quelle'), device.source], [$t('Externe ID'), device.external_id], [$t('Cybertools-ID'), device.cybertools_device_id], [$t('Angelegt'), formatDate(device.created_at)], [$t('Geändert'), formatDate(device.updated_at)], [$t('Zuletzt gesehen'), device.last_observed_at && formatDate(device.last_observed_at)], ['API', `/api/v1/devices/${device.id}`]]"
        :raw="deviceRaw"
      />

      <form v-if="editForm" class="card grid gap-3 md:grid-cols-4" @submit.prevent="saveDevice">
        <div><label class="label">{{ $t('Name') }}</label><input v-model="editForm.name" class="input" required /></div>
        <div><label class="label">{{ $t('Typ') }}</label><select v-model="editForm.type" class="input"><option v-for="(t, k) in meta?.device_types" :key="k" :value="k">{{ t }}</option></select></div>
        <div><label class="label">{{ $t('Status') }}</label><select v-model="editForm.status" class="input"><option v-for="(t, k) in meta?.statuses" :key="k" :value="k">{{ t }}</option></select></div>
        <div>
          <label class="label">{{ $t('Ort') }}</label>
          <select v-model="editForm.location_id" class="input"><option :value="null">{{ $t('– ohne Ort –') }}</option><option v-for="l in locations" :key="l.id" :value="l.id">{{ l.path }}</option></select>
        </div>
        <div><label class="label">{{ $t('Unterste HE') }}</label><input v-model.number="editForm.rack_position" type="number" min="1" max="60" class="input" /></div>
        <div><label class="label">{{ $t('Höhe (HE)') }}</label><input v-model.number="editForm.rack_units" type="number" min="1" max="60" class="input" /></div>
        <div><label class="label">{{ $t('Gewicht kg') }}</label><input v-model.number="editForm.weight_kg" type="number" min="0" step="0.1" class="input" /></div>
        <div class="flex gap-2">
          <div class="flex-1"><label class="label">{{ $t('Leistung W') }}</label><input v-model.number="editForm.power_w" type="number" min="0" class="input" /></div>
          <div class="w-24" :title="$t('Bei USV/PDU die Phase der Einspeisung; andere Geräte erben die Phase über ihr Stromkabel')">
            <label class="label">{{ $t('Phase') }}</label>
            <select v-model="editForm.phase" class="input"><option :value="null">–</option><option v-for="p in ['L1', 'L2', 'L3', '3P']" :key="p" :value="p">{{ p }}</option></select>
          </div>
        </div>
        <div><label class="label">{{ $t('Hersteller') }}</label><input v-model="editForm.manufacturer" class="input" /></div>
        <div><label class="label">{{ $t('Modell') }}</label><input v-model="editForm.model" class="input" /></div>
        <div><label class="label">{{ $t('Seriennummer') }}</label><input v-model="editForm.serial" class="input" /></div>
        <div><label class="label">{{ $t('Inventarnummer') }}</label><input v-model="editForm.asset_tag" class="input" /></div>
        <div><label class="label">{{ $t('MAC') }}</label><input v-model="editForm.mac_address" class="input" /></div>
        <div><label class="label">{{ $t('Management-IP') }}</label><input v-model="editForm.mgmt_ip" class="input" /></div>
        <div><label class="label">{{ $t('Stack-Gruppe') }}</label><input v-model="editForm.stack_group" class="input" /></div>
        <div><label class="label">{{ $t('Stack-Einheit') }}</label><input v-model.number="editForm.stack_unit" type="number" min="1" max="16" class="input" /></div>
        <CustomFieldInputs :fields="deviceFields" :values="editForm.custom" />
        <textarea v-model="editForm.description" class="input md:col-span-4" rows="2" :placeholder="$t('Beschreibung')" />
        <div v-if="editRack" class="md:col-span-2 lg:col-span-1">
          <RackElevation :rack-id="editRack.id" :units="editForm.rack_units || 1" :position="editForm.rack_position" :device-id="device.id" :device-name="editForm.name" compact @pick="(u) => (editForm.rack_position = u)" />
        </div>
        <div class="flex justify-end gap-2 md:col-span-4"><button type="button" class="btn-secondary" @click="editForm = null">{{ $t('Abbrechen') }}</button><button class="btn-primary">{{ $t('Speichern') }}</button></div>
      </form>

      <PortFaceplate v-if="device.ports.length > 1" :ports="device.ports" :customer-id="device.customer_id" :selected="open" :passive="isPassthrough" @select="selectPort" />

      <section class="space-y-2">
        <div class="flex items-center justify-between">
          <h2 class="text-lg font-semibold">{{ $t('Ports') }} <span class="text-sm font-normal text-gray-500">({{ device.ports.length }})</span></h2>
          <button v-if="canEdit" class="btn-secondary" @click="newPort = { name: '', type: 'rj45' }"><Plus class="h-4 w-4" /> {{ $t('Port') }}</button>
        </div>
        <form v-if="newPort" class="card flex flex-wrap gap-2" @submit.prevent="addPort">
          <input v-model="newPort.name" class="input w-48" :placeholder="$t('Name')" required />
          <select v-model="newPort.type" class="input w-auto"><option v-for="(t, k) in meta?.port_types" :key="k" :value="k">{{ t }}</option></select>
          <button type="button" class="btn-secondary" @click="newPort = null">{{ $t('Abbrechen') }}</button><button class="btn-primary">{{ $t('Anlegen') }}</button>
        </form>

        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head">
              <tr>
                <th class="w-6 px-2 py-2"></th><th class="px-3 py-2">{{ $t('Port') }}</th><th class="hidden px-3 py-2 md:table-cell">{{ $t('Speed') }}</th><th class="hidden px-3 py-2 md:table-cell">{{ $t('VLANs Soll / Ist') }}</th>
                <th class="px-3 py-2">{{ $t('Verbunden mit') }}</th><th v-if="!isPassthrough" class="hidden px-3 py-2 md:table-cell">{{ $t('LLDP') }}</th><th v-if="!isPassthrough" class="hidden px-3 py-2 md:table-cell">{{ $t('Clients') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-800">
              <template v-for="port in device.ports" :key="port.id">
                <tr :id="`port-${port.id}`" class="cursor-pointer hover:bg-gray-900/50" :class="open === port.id && 'bg-gray-900/60'" @click="toggle(port)">
                  <td class="px-2 py-2 text-gray-500"><component :is="open === port.id ? ChevronDown : ChevronRight" class="h-4 w-4" /></td>
                  <td class="whitespace-nowrap px-3 py-2">
                    <span class="mr-2 inline-block h-2.5 w-2.5 rounded-full align-middle" :class="operClass(port)" :title="operTitle(port)" />
                    <span class="font-medium">{{ port.name }}</span>
                    <span v-if="port.observed.name && port.observed.name !== port.name" class="ml-1 text-xs text-gray-500">„{{ port.observed.name }}“</span>
                    <span v-if="port.status !== 'active'" class="ml-1 text-xs text-gray-500">({{ label(meta?.statuses, port.status) }})</span>
                    <span v-if="port.observed.poe_power_w" class="ml-1 text-xs text-amber-400" :title="$t('PoE-Leistung')">{{ port.observed.poe_power_w }} W</span>
                    <div v-if="port.observed.speed || port.expected.vlans?.length || port.observed.vlans?.length" class="text-xs text-gray-500 md:hidden">
                      {{ [port.observed.speed ? formatSpeed(port.observed.speed) : null, formatVlans(port.observed.vlans?.length ? port.observed.vlans : port.expected.vlans)].filter((v) => v && v !== '–').join(' · ') }}
                    </div>
                  </td>
                  <td class="hidden whitespace-nowrap px-3 py-2 text-gray-400 md:table-cell">
                    {{ formatSpeed(port.observed.speed) }}<span v-if="port.expected.speed" class="text-xs text-gray-500"> / {{ formatSpeed(port.expected.speed) }}</span>
                  </td>
                  <td class="hidden whitespace-nowrap px-3 py-2 md:table-cell" :class="vlanState(port)">
                    <span class="text-gray-400">{{ formatVlans(port.expected.vlans) }}</span> / {{ formatVlans(port.observed.vlans) }}
                  </td>
                  <td class="px-3 py-2">
                    <div v-for="l in port.links" :key="l.connection_id + (l.peer?.port_id || '')" class="md:whitespace-nowrap">
                      <RouterLink v-if="l.peer" :to="{ name: 'device', params: { id: l.peer.device_id }, query: { port: l.peer.port_id } }" class="hover:text-blue-400" @click.stop>
                        {{ l.peer.device_name }} · {{ l.peer.port_name }}
                      </RouterLink>
                      <span v-else class="text-gray-500">{{ $t('offenes Kabelende') }}</span>
                      <span v-if="l.actual && !l.expected" class="ml-1 rounded bg-gray-800 px-1 text-xs text-gray-400" :title="$t('Ist, nicht als Soll bestätigt')">{{ $t('Ist') }}</span>
                      <span v-if="!l.actual && l.expected" class="ml-1 rounded bg-amber-900/60 px-1 text-xs text-amber-300" :title="$t('nur geplant')">{{ $t('geplant') }}</span>
                    </div>
                    <span v-if="!port.links.length" class="text-gray-600">–</span>
                  </td>
                  <td v-if="!isPassthrough" class="hidden px-3 py-2 text-gray-400 md:table-cell">
                    <div v-for="n in port.neighbors.slice(0, 2)" :key="n.chassis_id + n.port_id" class="whitespace-nowrap">{{ n.sys_name || n.chassis_id }} · {{ n.port_id || n.port_desc }}</div>
                    <span v-if="!port.neighbors.length" class="text-gray-600">–</span>
                  </td>
                  <td v-if="!isPassthrough" class="hidden px-3 py-2 text-gray-400 md:table-cell">
                    <span v-if="port.nodes.length" :title="port.nodes.map((n) => n.hostname || n.mac_address).join(', ')">{{ port.nodes[0].hostname || port.nodes[0].mac_address }}<template v-if="port.nodes.length > 1"> +{{ port.nodes.length - 1 }}</template></span>
                    <span v-else class="text-gray-600">–</span>
                  </td>
                </tr>
                <tr v-if="open === port.id">
                  <td></td>
                  <td colspan="6" class="space-y-4 px-3 pb-4 pt-1">
                    <dl v-if="portFields.some((f) => port.custom?.[f.key] !== undefined)" class="grid grid-cols-2 gap-x-6 gap-y-1 text-sm md:grid-cols-4"><CustomFieldValues :fields="portFields" :values="port.custom" /></dl>
                    <div>
                      <div class="label">{{ $t('Kabelweg') }}</div>
                      <TracePanel :key="`${port.id}-${reloads}`" :port-id="port.id" />
                    </div>
                    <div v-if="port.neighbors.length">
                      <div class="label">{{ $t('LLDP-Nachbarn') }}</div>
                      <div v-for="n in port.neighbors" :key="n.chassis_id + n.port_id" class="text-sm text-gray-300">
                        {{ n.sys_name || '–' }} · {{ n.port_id }} <span class="text-gray-500">({{ n.chassis_id }}<template v-if="n.mgmt_ip">, {{ n.mgmt_ip }}</template>; {{ label(SOURCE_LABELS, n.source) }}, {{ formatDate(n.last_seen_at) }})</span>
                      </div>
                    </div>
                    <div v-if="port.nodes.length">
                      <div class="label">{{ $t('Clients (zuletzt gesehen)') }}</div>
                      <div v-for="n in port.nodes" :key="n.mac_address" class="text-sm text-gray-300">
                        {{ n.hostname || '–' }} · {{ n.mac_address }}<template v-if="n.ip"> · {{ n.ip }}</template><template v-if="n.vlan"> {{ $t('· VLAN {vlan}', { vlan: n.vlan }) }}</template>
                        <span class="text-gray-500">({{ formatDate(n.last_seen_at) }})</span>
                      </div>
                    </div>
                    <div v-if="port.links.length">
                      <div class="label">{{ $t('Kabel') }}</div>
                      <div v-for="l in port.links" :key="'rm' + l.connection_id" class="text-sm text-gray-300">
                        <div class="flex flex-wrap items-center gap-2">
                          {{ l.peer ? `${l.peer.device_name} · ${l.peer.port_name}` : $t('offenes Kabelende') }}
                          <span v-if="l.cable_name || l.cable_type || l.length_m" class="text-xs text-gray-500">{{ [l.cable_name, l.cable_type, l.length_m ? `${l.length_m} m` : null].filter(Boolean).join(' · ') }}</span>
                          <template v-if="canEdit">
                            <button class="text-gray-500 hover:text-white" :title="$t('Kabel bearbeiten')" :aria-label="$t('Kabel bearbeiten')" @click="editCable(l)"><Pencil class="h-4 w-4" /></button>
                            <button class="text-gray-500 hover:text-red-400" :title="$t('Verbindung entfernen')" :aria-label="$t('Verbindung entfernen')" @click="removeLink(l)"><Unplug class="h-4 w-4" /></button>
                          </template>
                        </div>
                        <dl v-if="cableFields.length" class="mt-1 grid grid-cols-2 gap-x-6 gap-y-1 md:grid-cols-4"><CustomFieldValues :fields="cableFields" :values="l.custom" /></dl>
                        <form v-if="cableForm && cableForm.id === l.connection_id" class="mt-2 grid gap-3 md:grid-cols-4" @submit.prevent="saveCable">
                          <div><label class="label">{{ $t('Kabel') }}</label><input v-model="cableForm.cable_name" class="input" /></div>
                          <div><label class="label">{{ $t('Kabeltyp') }}</label><input v-model="cableForm.cable_type" class="input" /></div>
                          <div><label class="label">{{ $t('Länge (m)') }}</label><input v-model.number="cableForm.length_m" type="number" min="0" step="0.5" class="input" /></div>
                          <CustomFieldInputs :fields="cableFields" :values="cableForm.custom" />
                          <div class="flex justify-end gap-2 md:col-span-4"><button type="button" class="btn-secondary" @click="cableForm = null">{{ $t('Abbrechen') }}</button><button class="btn-primary">{{ $t('Speichern') }}</button></div>
                        </form>
                      </div>
                    </div>
                    <ConnectPanel v-if="connecting === port.id" :port="port" :customer-id="device.customer_id" @done="connected" @cancel="connecting = null" />
                    <div v-if="(canEdit || automation?.available) && !portForm && connecting !== port.id" class="flex flex-wrap gap-2">
                      <button v-if="canEdit" class="btn-secondary" @click="connecting = port.id"><Cable class="h-4 w-4" /> {{ $t('Verbinden') }}</button>
                      <button v-if="canEdit" class="btn-secondary" @click="editPort(port)"><Pencil class="h-4 w-4" /> {{ $t('Port / Soll bearbeiten') }}</button>
                      <button v-if="automation?.available" class="btn-secondary" @click="automation.planFor(port)"><Terminal class="h-4 w-4" /> {{ $t('Auf dem Gerät ändern') }}</button>
                      <button v-if="automation?.canPoeCycle && hasPoe(port)" class="btn-secondary" :title="$t('PoE kurz ab- und wieder einschalten (Neustart des angeschlossenen Geräts)')" @click="poeCycle(port)"><Zap class="h-4 w-4" /> {{ $t('PoE neu starten') }}</button>
                      <button v-if="canEdit" class="btn-secondary" :title="$t('Port löschen')" :aria-label="$t('Port löschen')" @click="removePort(port)"><Trash2 class="h-4 w-4" /></button>
                    </div>
                    <form v-if="portForm && portForm.id === port.id" class="grid gap-3 md:grid-cols-4" @submit.prevent="savePort">
                      <div><label class="label">{{ $t('Name') }}</label><input v-model="portForm.name" class="input" required /></div>
                      <div><label class="label">{{ $t('Typ') }}</label><select v-model="portForm.type" class="input"><option v-for="(t, k) in meta?.port_types" :key="k" :value="k">{{ t }}</option></select></div>
                      <div><label class="label">{{ $t('Status') }}</label><select v-model="portForm.status" class="input"><option v-for="(t, k) in meta?.statuses" :key="k" :value="k">{{ t }}</option></select></div>
                      <div class="flex items-end gap-4 pb-2 text-sm text-gray-400">
                        <label class="flex items-center gap-1"><input v-model="portForm.poe" type="checkbox" /> {{ $t('PoE') }}</label>
                        <label class="flex items-center gap-1" :title="$t('Port reicht durch (zwei Verbindungen)')"><input v-model="portForm.coupling" type="checkbox" /> {{ $t('Durchreiche') }}</label>
                      </div>
                      <div><label class="label">{{ $t('Soll-Speed (Mbit/s)') }}</label><input v-model.number="portForm.expected_speed" type="number" min="0" class="input" /></div>
                      <div><label class="label">{{ $t('Soll-VLANs') }}</label><input v-model="portForm.vlans" class="input" placeholder="10u 20t 30t" /></div>
                      <div><label class="label">{{ $t('Soll-IP') }}</label><input v-model="portForm.expected_ip" class="input" /></div>
                      <div><label class="label">{{ $t('Soll-Hostname') }}</label><input v-model="portForm.expected_hostname" class="input" /></div>
                      <CustomFieldInputs :fields="portFields" :values="portForm.custom" />
                      <textarea v-model="portForm.description" class="input md:col-span-4" rows="2" :placeholder="$t('Beschreibung')" />
                      <div class="flex flex-wrap justify-between gap-2 md:col-span-4">
                        <button type="button" class="text-sm text-blue-400 hover:text-blue-300" :disabled="!port.observed.observed_at" @click="adoptObserved(port)">{{ $t('Ist-Werte als Soll übernehmen') }}</button>
                        <div class="flex gap-2"><button type="button" class="btn-secondary" @click="portForm = null">{{ $t('Abbrechen') }}</button><button class="btn-primary">{{ $t('Speichern') }}</button></div>
                      </div>
                    </form>
                    <ExpertDetails v-if="expert" compact :title="$t('Technische Details zum Port')" :ids="portIds(port)" :raw="port" />
                  </td>
                </tr>
              </template>
              <tr v-if="!device.ports.length"><td colspan="7" class="px-4 py-3 text-gray-500">{{ $t('Keine Ports.') }}</td></tr>
            </tbody>
          </table>
        </div>
        <p class="text-xs text-gray-500">{{ $t('VLANs: u = untagged, t = tagged. Grün = Soll und Ist stimmen, gelb = Abweichung. Punkt: grün up, rot down, grau deaktiviert/nie beobachtet.') }}</p>
      </section>

      <AttachmentsPanel kind="devices" :id="device.id" />

      <DeviceAutomation v-if="!isPassthrough && meta?.infrastructure_types?.includes(device.type) !== false" ref="automation" :device-id="device.id" :customer-id="device.customer_id" :ports="device.ports" />
      <DeviceConfigs v-if="!isPassthrough && meta?.infrastructure_types?.includes(device.type) !== false" :device-id="device.id" />
    </template>
  </div>
</template>
