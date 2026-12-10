<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Ban, ChevronDown, ChevronRight, Eye, Layers, Play, Plus, Trash2, X } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { formatDate, pageInfo } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const route = useRoute()
const router = useRouter()

const meta = ref(null) // Geräte, Vorlagen, Strategien, Rechte
const batches = ref([])
const statuses = ref({})
const info = ref(null)
const error = ref('')
const notice = ref('')
const form = ref(null)
const preview = ref(null)
const busy = ref(false)
const detail = ref(null)
const openChange = ref(null)
const changes = ref([])
const changesInfo = ref(null)
const changeFilter = ref('open')
let timer = null

const devices = computed(() => meta.value?.data || [])
const templates = computed(() => meta.value?.templates || {})
const can = computed(() => meta.value?.can || {})

const BATCH_CLASS = { pending: 'text-blue-300', running: 'text-blue-400', stopped: 'text-amber-400', done: 'text-green-400', partial: 'text-amber-400', cancelled: 'text-gray-500' }
const DEVICE_STATUS = { pending: [t('wartet'), 'text-gray-400'], running: [t('läuft'), 'text-blue-400'], done: [t('fertig'), 'text-green-400'], failed: [t('Fehler'), 'text-red-400'], cancelled: [t('abgebrochen'), 'text-gray-500'] }
const CHANGE_LABELS = {
  pending: t('vorgemerkt'), queued: t('beim Sensor'), done: t('ausgeführt'), failed: t('fehlgeschlagen'), skipped: t('übersprungen'), discarded: t('verworfen'),
  rolled_back: t('zurückgebaut'), rollback_failed: t('Rückbau fehlgeschlagen'), cancelled: t('entfernt'),
}
const CHANGE_CLASS = {
  pending: 'text-blue-300', queued: 'text-blue-400', done: 'text-green-400', failed: 'text-red-400', skipped: 'text-gray-400',
  discarded: 'text-amber-400', rolled_back: 'text-amber-400', rollback_failed: 'text-red-400', cancelled: 'text-gray-500',
}

async function loadMeta() {
  meta.value = (await api.get(`/api/v1/customers/${props.id}/automation/devices`)).data
}
async function loadBatches(page = 1) {
  const { data } = await api.get(`/api/v1/customers/${props.id}/automation/batches`, { params: { page } })
  batches.value = data.data
  statuses.value = data.statuses
  info.value = pageInfo(data)
}
async function loadChanges(page = 1) {
  const { data } = await api.get(`/api/v1/customers/${props.id}/automation/changes`, { params: { page, per_page: 25, status: changeFilter.value || undefined } })
  changes.value = data.data
  changesInfo.value = pageInfo(data)
}
async function load() {
  error.value = ''
  try {
    await Promise.all([loadMeta(), loadBatches(), loadChanges()])
    if (route.query.batch) await openBatch(route.query.batch)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// --- Rollout planen
function newStep(prev = null) {
  const vlan = prev?.variables.vlan_id || prev?.variables.vlans || ''
  const template = prev ? (templates.value.add_trunk_vlans ? 'add_trunk_vlans' : Object.keys(templates.value)[0]) : (templates.value.create_vlan ? 'create_vlan' : Object.keys(templates.value)[0])
  const step = { template, variables: {}, devices: [], ports: {}, expanded: {}, filter: '' }
  if (vlan) step.variables[template === 'add_trunk_vlans' ? 'vlans' : 'vlan_id'] = vlan
  return step
}
function startForm() {
  form.value = { name: '', stop_on_error: true, strategy: '', steps: [newStep()] }
  preview.value = null
  closeBatch()
}
const scopeOf = (step) => templates.value[step.template]?.scope || 'port'
// Vorlagen-Variablen ohne „interface“ (kommt bei Ports aus dem Port)
const varsOf = (step) => Object.entries(templates.value[step.template]?.variables || {}).filter(([k]) => !(scopeOf(step) === 'port' && k === 'interface'))
const supports = (step, d) => !d.family || (meta.value.families[step.template] || []).includes(d.family)
const usable = (step) => devices.value.filter((d) => supports(step, d) && (scopeOf(step) === 'port' || d.target_device_id === d.id))

function toggleDevice(step, id) {
  step.devices = step.devices.includes(id) ? step.devices.filter((x) => x !== id) : [...step.devices, id]
}
function togglePort(step, deviceId, portId) {
  const list = step.ports[deviceId] || []
  step.ports[deviceId] = list.includes(portId) ? list.filter((x) => x !== portId) : [...list, portId]
}
const visiblePorts = (step, d) => {
  const f = step.filter.trim().toLowerCase()
  return f ? d.ports.filter((p) => `${p.name} ${p.observed_name || ''} ${p.description || ''}`.toLowerCase().includes(f)) : d.ports
}
function selectPorts(step, d, mode) {
  const ports = visiblePorts(step, d)
  step.ports[d.id] = mode === 'none' ? [] : ports.filter((p) => mode === 'all' || p.trunk).map((p) => p.id)
}
function selectTrunksEverywhere(step) {
  for (const d of usable(step)) step.ports[d.id] = d.ports.filter((p) => p.trunk).map((p) => p.id)
}
const selectedCount = (step) => (scopeOf(step) === 'device' ? step.devices.length : Object.values(step.ports).reduce((n, l) => n + l.length, 0))
function addStep() {
  form.value.steps.push(newStep(form.value.steps.at(-1)))
}

function body() {
  return {
    name: form.value.name || null,
    stop_on_error: form.value.stop_on_error,
    strategy: form.value.strategy || null,
    steps: form.value.steps.map((s) => {
      const allowed = varsOf(s).map(([k]) => k)
      return {
        template: s.template,
        variables: Object.fromEntries(Object.entries(s.variables).filter(([k, v]) => allowed.includes(k) && v !== '' && v != null)),
        targets: scopeOf(s) === 'device'
          ? s.devices.map((id) => ({ device_id: id }))
          : Object.entries(s.ports).filter(([, ids]) => ids.length).map(([device_id, port_ids]) => ({ device_id, port_ids })),
      }
    }),
  }
}
watch(() => form.value && JSON.stringify(body()), () => { preview.value = null })

async function showPreview() {
  error.value = ''
  notice.value = ''
  try {
    preview.value = (await api.post(`/api/v1/customers/${props.id}/automation/batches/preview`, body())).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function create(start) {
  if (start && !confirm(t('Rollout „{name}“ mit {changes} Änderung(en) auf {length} Gerät(en) jetzt starten?', { name: form.value.name, changes: preview.value.changes, length: preview.value.devices.length }))) return
  error.value = ''
  busy.value = true
  try {
    const { data } = await api.post(`/api/v1/customers/${props.id}/automation/batches`, { ...body(), start })
    notice.value = data.message || (start ? t('Rollout gestartet.') : t('Rollout angelegt.'))
    form.value = null
    preview.value = null
    await Promise.all([loadBatches(), loadChanges()])
    openBatch(data.data.id)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

// --- Rollout ansehen und steuern
async function openBatch(id) {
  clearTimeout(timer)
  try {
    const { data } = await api.get(`/api/v1/automation-batches/${id}`)
    detail.value = data
    if (route.query.batch !== id) router.replace({ query: { ...route.query, batch: id } })
    if (data.data.status === 'running') {
      timer = setTimeout(() => { openBatch(id); loadBatches(info.value?.page || 1); loadChanges(changesInfo.value?.page || 1) }, 4000)
    }
  } catch (e) {
    error.value = errorMessage(e)
  }
}
function closeBatch() {
  clearTimeout(timer)
  detail.value = null
  if (route.query.batch) router.replace({ query: { ...route.query, batch: undefined } })
}
async function control(action) {
  const b = detail.value.data
  if (action === 'cancel' && !confirm(t('Rollout abbrechen? Vorgemerkte Änderungen werden entfernt; eine laufende Sitzung läuft zu Ende.'))) return
  error.value = ''
  try {
    await api.post(`/api/v1/automation-batches/${b.id}/${action}`)
  } catch (e) {
    error.value = errorMessage(e)
  }
  openBatch(b.id)
  loadBatches(info.value?.page || 1)
  loadChanges()
}
const progress = (b) => t('{devices_done}/{devices} Geräte', { devices_done: b.summary.devices_done, devices: b.summary.devices })

onMounted(load)
onBeforeUnmount(() => clearTimeout(timer))
watch(changeFilter, () => loadChanges())
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-4">
      <ErrorBox :message="error" />
      <p v-if="notice" class="text-sm text-green-400">{{ notice }}</p>

      <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-sm text-gray-400">
          {{ $t('Rollouts über mehrere Switches: Schritte aus Vorlagen, je Gerät eine SSH-Sitzung über den Sensor, Gerät für Gerät.') }}
        </p>
        <button v-if="can.execute && !form" class="btn-primary" :disabled="!devices.length" @click="startForm"><Plus class="h-4 w-4" /> {{ $t('Neuer Rollout') }}</button>
      </div>
      <p v-if="meta && !devices.length" class="text-sm text-gray-500">{{ $t('Kein Gerät mit SSH-Zugang. Den Zugang legt man am Gerät unter „SSH-Automation“ an.') }}</p>

      <!-- Assistent -->
      <form v-if="form" class="card space-y-4" @submit.prevent="showPreview">
        <div class="flex items-center justify-between">
          <h2 class="flex items-center gap-2 font-semibold"><Layers class="h-5 w-5 text-blue-500" /> {{ $t('Neuer Rollout') }}</h2>
          <button type="button" class="text-gray-500 hover:text-white" :title="$t('Schließen')" :aria-label="$t('Schließen')" @click="form = null"><X class="h-4 w-4" /></button>
        </div>
        <div class="grid gap-3 md:grid-cols-3">
          <input v-model="form.name" class="input" :placeholder="$t('Name, z. B. VLAN 30 Kameras')" required maxlength="150" />
          <select v-model="form.strategy" class="input">
            <option value="">{{ $t('Fehlerstrategie je Gerät: wie am Zugang') }}</option>
            <option v-for="(l, k) in meta.strategies" :key="k" :value="k">{{ l }}</option>
          </select>
          <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="form.stop_on_error" type="checkbox" /> {{ $t('Nach dem ersten Gerät mit Fehler anhalten') }}</label>
        </div>

        <div v-for="(step, i) in form.steps" :key="i" class="space-y-3 rounded-lg border border-gray-800 p-3">
          <div class="flex flex-wrap items-center gap-2">
            <span class="text-sm font-medium text-gray-400">{{ $t('Schritt {p0}', { p0: i + 1 }) }}</span>
            <select v-model="step.template" class="input w-auto">
              <option v-for="(t, k) in templates" :key="k" :value="k">{{ t.label }}{{ t.scope === 'device' ? $t(' (ganzes Gerät)') : '' }}</option>
            </select>
            <span class="text-xs text-gray-500">{{ selectedCount(step) }} {{ scopeOf(step) === 'device' ? $t('Gerät(e)') : $t('Port(s)') }}</span>
            <button v-if="form.steps.length > 1" type="button" class="ml-auto text-gray-500 hover:text-red-400" :title="$t('Schritt entfernen')" :aria-label="$t('Schritt entfernen')" @click="form.steps.splice(i, 1)"><Trash2 class="h-4 w-4" /></button>
          </div>
          <div v-if="varsOf(step).length" class="grid gap-3 md:grid-cols-3">
            <input v-for="[name, v] in varsOf(step)" :key="name" v-model="step.variables[name]" class="input"
              :type="v.type === 'vlan' ? 'number' : 'text'" :min="v.type === 'vlan' ? 1 : undefined" :max="v.type === 'vlan' ? 4094 : undefined"
              :placeholder="`${v.label}${name === 'description' ? $t(' (leer = aus dem Kabelweg)') : v.required ? '' : $t(' (optional)')}${v.type === 'vlan_list' ? $t(', z. B. 10,20,30-40') : ''}`"
              :required="v.required && name !== 'description'" />
          </div>

          <!-- Ziele: ganze Geräte -->
          <div v-if="scopeOf(step) === 'device'" class="flex flex-wrap gap-2">
            <button v-for="d in usable(step)" :key="d.id" type="button" class="rounded-lg border px-3 py-1.5 text-sm"
              :class="step.devices.includes(d.id) ? 'border-blue-500 bg-blue-500/10 text-white' : 'border-gray-800 text-gray-400 hover:text-white'"
              @click="toggleDevice(step, d.id)">
              {{ d.name }} <span class="text-xs text-gray-500">{{ d.profile_label }}</span>
            </button>
            <button type="button" class="text-xs text-gray-500 hover:text-white" @click="step.devices = usable(step).map((d) => d.id)">{{ $t('alle') }}</button>
            <button type="button" class="text-xs text-gray-500 hover:text-white" @click="step.devices = []">{{ $t('keine') }}</button>
          </div>

          <!-- Ziele: Ports je Gerät -->
          <div v-else class="space-y-2">
            <div class="flex flex-wrap items-center gap-2">
              <input v-model="step.filter" class="input w-64" :placeholder="$t('Ports filtern (Name, Beschreibung)')" />
              <button type="button" class="btn-secondary text-xs" @click="selectTrunksEverywhere(step)">{{ $t('Alle Trunks wählen') }}</button>
            </div>
            <div v-for="d in usable(step)" :key="d.id" class="rounded-lg border border-gray-800">
              <div class="flex flex-wrap items-center gap-2 px-3 py-2 text-sm">
                <button type="button" class="flex items-center gap-1 font-medium" @click="step.expanded[d.id] = !step.expanded[d.id]">
                  <component :is="step.expanded[d.id] ? ChevronDown : ChevronRight" class="h-4 w-4 text-gray-500" /> {{ d.name }}
                </button>
                <span class="text-xs text-gray-500">{{ d.profile_label }}<template v-if="d.target_device_id !== d.id"> {{ $t('· Stack') }}</template><template v-if="d.location"> · {{ d.location }}</template></span>
                <span v-if="(step.ports[d.id] || []).length" class="text-xs text-blue-400">{{ $t('{p0} gewählt', { p0: step.ports[d.id].length }) }}</span>
                <span class="ml-auto flex gap-2 text-xs text-gray-500">
                  <button type="button" class="hover:text-white" @click="selectPorts(step, d, 'trunk'); step.expanded[d.id] = true">{{ $t('Trunks') }}</button>
                  <button type="button" class="hover:text-white" @click="selectPorts(step, d, 'all'); step.expanded[d.id] = true">{{ $t('alle') }}</button>
                  <button type="button" class="hover:text-white" @click="selectPorts(step, d, 'none')">{{ $t('keine') }}</button>
                </span>
              </div>
              <div v-if="step.expanded[d.id]" class="flex flex-wrap gap-1 border-t border-gray-800 p-2">
                <button v-for="p in visiblePorts(step, d)" :key="p.id" type="button" class="rounded border px-2 py-0.5 font-mono text-xs"
                  :class="(step.ports[d.id] || []).includes(p.id) ? 'border-blue-500 bg-blue-500/15 text-white' : 'border-gray-800 text-gray-400 hover:text-white'"
                  :title="[p.observed_name, p.description, p.vlans.map((v) => `${v.vlan}${v.tagged ? 't' : 'u'}${v.expected ? $t(' (Soll)') : ''}`).join(', ')].filter(Boolean).join(' · ')"
                  @click="togglePort(step, d.id, p.id)">
                  {{ p.name }}<span v-if="p.trunk" class="ml-1 text-amber-400">T</span><span v-if="p.admin_status === 'down'" class="ml-1 text-gray-600">↓</span>
                </button>
                <span v-if="!visiblePorts(step, d).length" class="text-xs text-gray-500">{{ $t('keine Ports') }}</span>
              </div>
            </div>
          </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2">
          <button type="button" class="btn-secondary" :disabled="form.steps.length >= 20" @click="addStep"><Plus class="h-4 w-4" /> {{ $t('Schritt') }}</button>
          <button class="btn-secondary"><Eye class="h-4 w-4" /> {{ $t('Vorschau') }}</button>
        </div>

        <!-- Vorschau -->
        <div v-if="preview" class="space-y-3">
          <p class="text-sm" :class="preview.errors ? 'text-red-400' : 'text-gray-400'">
            {{ $t('{changes} Änderung(en) auf {length} Gerät(en)', { changes: preview.changes, length: preview.devices.length }) }}<template v-if="preview.errors"> {{ $t('· {errors} Fehler – bitte korrigieren', { errors: preview.errors }) }}</template>
          </p>
          <div class="grid gap-3 lg:grid-cols-2">
            <div v-for="(g, n) in preview.devices" :key="g.device.id" class="rounded-lg border p-3" :class="g.error || g.items.some((x) => x.error) ? 'border-red-900' : 'border-gray-800'">
              <div class="mb-2 text-sm"><span class="text-gray-500">{{ n + 1 }}.</span> <span class="font-medium">{{ g.device.name }}</span> <span class="text-xs text-gray-500">{{ g.profile_label }}</span></div>
              <p v-if="g.error" class="text-sm text-red-400">{{ g.error }}</p>
              <p v-for="(x, k) in g.items.filter((x) => x.error)" :key="`e${k}`" class="text-sm text-red-400">{{ x.template_label }}: {{ x.error }}</p>
              <p v-for="(w, k) in [...new Set(g.items.flatMap((x) => x.warnings))]" :key="`w${k}`" class="text-xs text-amber-400">{{ w }}</p>
              <pre v-if="g.session.length" class="max-h-64 overflow-auto rounded bg-gray-900 p-2 text-xs"><template v-for="(cmd, k) in g.session" :key="k"><span :class="g.items.some((x) => x.commands.includes(cmd)) ? 'text-white' : 'text-gray-500'">{{ cmd }}</span>
</template></pre>
            </div>
          </div>
          <div v-if="!preview.errors && preview.changes" class="flex flex-wrap justify-end gap-2">
            <button type="button" class="btn-secondary" :disabled="busy || !form.name" @click="create(false)">{{ $t('Nur anlegen') }}</button>
            <button type="button" class="btn-primary" :disabled="busy || !form.name" @click="create(true)"><Play class="h-4 w-4" /> {{ $t('Anlegen und starten') }}</button>
          </div>
        </div>
      </form>

      <!-- Rollout-Details -->
      <div v-if="detail" class="card space-y-3">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <h2 class="font-semibold">{{ detail.data.name }}</h2>
            <div class="text-sm">
              <span :class="BATCH_CLASS[detail.data.status]">{{ detail.data.status_label }}</span>
              <span class="text-gray-500"> · {{ progress(detail.data) }} · {{ detail.data.stop_on_error ? $t('hält bei Fehler an') : $t('läuft bei Fehler weiter') }}</span>
              <span class="text-gray-500"> {{ $t('· angelegt von {p0}, {p1}', { p0: detail.data.requested_by || '–', p1: formatDate(detail.data.created_at) }) }}</span>
              <span v-if="detail.data.finished_at" class="text-gray-500"> {{ $t('· beendet {p0}', { p0: formatDate(detail.data.finished_at) }) }}</span>
            </div>
            <div class="text-xs text-gray-500">
              <span v-for="(s, k) in detail.data.steps" :key="k">{{ k ? ' → ' : '' }}{{ s.template_label }}<template v-if="Object.keys(s.variables).length"> ({{ Object.values(s.variables).join(', ') }})</template></span>
            </div>
          </div>
          <div class="flex gap-2">
            <button v-if="can.execute && ['pending', 'stopped', 'partial'].includes(detail.data.status)" class="btn-primary" @click="control('start')">
              <Play class="h-4 w-4" /> {{ detail.data.status === 'pending' ? $t('Starten') : $t('Fortsetzen') }}
            </button>
            <button v-if="can.execute && !['done', 'cancelled'].includes(detail.data.status)" class="btn-secondary" @click="control('cancel')"><Ban class="h-4 w-4" /> {{ $t('Abbrechen') }}</button>
            <button class="btn-secondary" :title="$t('Schließen')" :aria-label="$t('Schließen')" @click="closeBatch"><X class="h-4 w-4" /></button>
          </div>
        </div>
        <div class="divide-y divide-gray-800 rounded-lg border border-gray-800">
          <div v-for="(g, n) in detail.data.devices" :key="g.device?.id || n" class="px-3 py-2 text-sm">
            <div class="flex flex-wrap items-baseline gap-2">
              <span class="text-gray-500">{{ n + 1 }}.</span>
              <RouterLink v-if="g.device" :to="{ name: 'device', params: { id: g.device.id }, hash: '#automation' }" class="font-medium hover:text-blue-400">{{ g.device.name }}</RouterLink>
              <span :class="DEVICE_STATUS[g.status][1]">{{ DEVICE_STATUS[g.status][0] }}</span>
              <span v-if="g.job?.error" class="text-xs text-red-400">{{ g.job.error }}</span>
            </div>
            <div v-for="c in g.changes" :key="c.id" class="ml-6">
              <button class="text-left" @click="openChange = openChange === c.id ? null : c.id">
                <span :class="CHANGE_CLASS[c.status]">{{ CHANGE_LABELS[c.status] || c.status }}</span>
                <span> · {{ c.template_label }}</span><span v-if="c.port" class="text-gray-400"> · {{ c.port.name }}</span>
              </button>
              <div v-if="c.error" class="text-xs text-red-400">{{ c.error }}</div>
              <pre v-if="openChange === c.id" class="mt-1 overflow-x-auto rounded bg-gray-900 p-2 text-xs"><template v-for="(r, k) in c.result?.commands || c.commands.map((command) => ({ command }))" :key="k"><span :class="{ ok: 'text-gray-300', error: 'text-red-400', skipped: 'text-gray-600' }[r.status] || 'text-gray-400'">{{ r.status === 'skipped' ? '· ' : '> ' }}{{ r.command }}</span>
<span v-if="r.output" class="text-gray-500">{{ r.output }}
</span></template></pre>
            </div>
          </div>
        </div>
      </div>

      <!-- Rollouts -->
      <div v-if="batches.length" class="card overflow-x-auto p-0">
        <table class="w-full text-sm">
          <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Rollout') }}</th><th class="px-4 py-2">{{ $t('Schritte') }}</th><th class="px-4 py-2">{{ $t('Status') }}</th><th class="px-4 py-2">{{ $t('Fortschritt') }}</th><th class="px-4 py-2">{{ $t('Angelegt') }}</th></tr></thead>
          <tbody class="divide-y divide-gray-800">
            <tr v-for="b in batches" :key="b.id" class="cursor-pointer hover:bg-gray-900" :class="{ 'bg-gray-900': detail?.data.id === b.id }" @click="openBatch(b.id)">
              <td class="px-4 py-2 font-medium">{{ b.name }}</td>
              <td class="px-4 py-2 text-gray-400">{{ b.steps.map((s) => s.template_label).join(' → ') }}</td>
              <td class="px-4 py-2" :class="BATCH_CLASS[b.status]">{{ b.status_label }}</td>
              <td class="px-4 py-2 text-gray-400">{{ progress(b) }}<span v-if="b.summary.devices_failed" class="text-red-400"> {{ $t('· {devices_failed} mit Fehler', { devices_failed: b.summary.devices_failed }) }}</span></td>
              <td class="px-4 py-2 text-gray-500">{{ b.requested_by }}, {{ formatDate(b.created_at) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <Pager :info="info" @page="loadBatches" />

      <!-- Alle Änderungen des Kunden -->
      <div class="flex items-center justify-between gap-2 pt-2">
        <h2 class="font-semibold">{{ $t('Änderungen') }}</h2>
        <select v-model="changeFilter" class="input w-auto text-sm">
          <option value="open">{{ $t('offen') }}</option>
          <option value="">{{ $t('alle') }}</option>
          <option value="failed">{{ $t('fehlgeschlagen') }}</option>
          <option value="done">{{ $t('ausgeführt') }}</option>
        </select>
      </div>
      <div v-if="changes.length" class="card overflow-x-auto p-0">
        <table class="w-full text-sm">
          <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Gerät') }}</th><th class="px-4 py-2">{{ $t('Änderung') }}</th><th class="px-4 py-2">{{ $t('Status') }}</th><th class="px-4 py-2">{{ $t('Rollout') }}</th><th class="px-4 py-2">{{ $t('Zeit') }}</th></tr></thead>
          <tbody class="divide-y divide-gray-800">
            <tr v-for="c in changes" :key="c.id">
              <td class="px-4 py-2"><RouterLink v-if="c.device" :to="{ name: 'device', params: { id: c.device.id }, hash: '#automation' }" class="hover:text-blue-400">{{ c.device.name }}</RouterLink></td>
              <td class="px-4 py-2">{{ c.template_label }}<span v-if="c.port" class="text-gray-400"> · {{ c.port.name }}</span><div v-if="c.error" class="text-xs text-red-400">{{ c.error }}</div></td>
              <td class="px-4 py-2" :class="CHANGE_CLASS[c.status]">{{ CHANGE_LABELS[c.status] || c.status }}</td>
              <td class="px-4 py-2 text-gray-400"><button v-if="c.batch" class="hover:text-blue-400" @click="openBatch(c.batch.id)">{{ c.batch.name }}</button></td>
              <td class="px-4 py-2 text-gray-500">{{ formatDate(c.executed_at || c.created_at) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="text-sm text-gray-500">{{ $t('Keine Änderungen.') }}</p>
      <Pager :info="changesInfo" @page="loadChanges" />
    </div>
  </div>
</template>
