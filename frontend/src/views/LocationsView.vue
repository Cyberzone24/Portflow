<script setup>
import { computed, onMounted, ref } from 'vue'
import { Box, Building, DoorOpen, Layers, Paperclip, Pencil, Plus, Rows3, Server, Trash2 } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import { useNetworkMeta } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import AttachmentsPanel from '../components/AttachmentsPanel.vue'
import RackElevation from '../components/RackElevation.vue'
import CustomFieldInputs from '../components/CustomFieldInputs.vue'
import { customForm, customPayload, fieldsFor, formatCustom } from '../utils/customFields'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const auth = useAuthStore()
const meta = useNetworkMeta()

const locations = ref([])
const sites = ref([])
const error = ref('')
const form = ref(null)
const attachmentsOf = ref(null)
const rackOf = ref(null)
const canEdit = computed(() => auth.can('network.write'))
const customFields = computed(() => fieldsFor(props.id, 'location'))
// Gesetzte eigene Felder kurz in der Zeile
const customSummary = (l) => customFields.value.map((f) => [f.label, formatCustom(f, l.custom?.[f.key])]).filter(([, v]) => v !== null).map(([k, v]) => `${k}: ${v}`).join(' · ')

const ICONS = { building: Building, floor: Layers, room: DoorOpen, rack: Server }
const PARENT_TYPES = { building: [], floor: ['building'], room: ['building', 'floor'], rack: ['building', 'floor', 'room'] }

const byId = computed(() => Object.fromEntries(locations.value.map((l) => [l.id, l])))
function depth(l) {
  let d = 0
  for (let p = byId.value[l.parent_id]; p; p = byId.value[p.parent_id]) d++
  return d
}
const parentOptions = computed(() =>
  form.value ? locations.value.filter((l) => PARENT_TYPES[form.value.type].includes(l.type) && l.site_id === form.value.site_id && l.id !== form.value.id) : [],
)

async function load() {
  error.value = ''
  try {
    const [l, c] = await Promise.all([api.get(`/api/v1/customers/${props.id}/locations`), api.get(`/api/v1/customers/${props.id}`)])
    locations.value = l.data.data
    sites.value = c.data.data.sites || []
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function create(parent = null) {
  const childType = { building: 'floor', floor: 'room', room: 'rack' }[parent?.type] || 'building'
  form.value = { type: childType, name: '', site_id: parent?.site_id || sites.value[0]?.id || '', parent_id: parent?.id || null, rack_units: null, max_load_kg: null, floor_area_m2: null, width_cm: null, depth_cm: null, pos_x_cm: null, pos_y_cm: null, rotation: null, description: '', custom: customForm(customFields.value, {}) }
}
function edit(l) {
  form.value = { ...l, custom: customForm(customFields.value, l.custom) }
}
const num = (v) => (v === '' || v === null || v === undefined ? null : Number(v))
async function save() {
  const f = form.value
  const payload = {
    type: f.type, name: f.name, site_id: f.site_id, parent_id: f.parent_id || null, description: f.description || null,
    rack_units: f.type === 'rack' ? f.rack_units || null : null,
    max_load_kg: f.type === 'rack' ? f.max_load_kg || null : null,
    floor_area_m2: f.type === 'room' ? f.floor_area_m2 || null : null,
    // 3D: Maße für Räume und Racks, Lage und Drehung nur für Racks
    width_cm: ['room', 'rack'].includes(f.type) ? f.width_cm || null : null,
    depth_cm: ['room', 'rack'].includes(f.type) ? f.depth_cm || null : null,
    pos_x_cm: f.type === 'rack' ? num(f.pos_x_cm) : null,
    pos_y_cm: f.type === 'rack' ? num(f.pos_y_cm) : null,
    rotation: f.type === 'rack' ? num(f.rotation) : null,
    custom: customFields.value.length ? customPayload(customFields.value, f.custom) : undefined,
  }
  try {
    if (f.id) await api.patch(`/api/v1/locations/${f.id}`, payload)
    else await api.post(`/api/v1/customers/${props.id}/locations`, payload)
    form.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function remove(l) {
  const extra = l.attachments_count ? t(' Dabei werden {attachments_count} Anhänge gelöscht.', { attachments_count: l.attachments_count }) : ''
  if (!confirm(t('„{path}“ löschen?{extra}', { path: l.path, extra }))) return
  try {
    await api.delete(`/api/v1/locations/${l.id}`)
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(load)
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-4">
      <ErrorBox :message="error" />
      <div class="flex items-center justify-between">
        <p class="text-sm text-gray-400">{{ $t('Gebäude, Etagen, Räume und Racks je Standort.') }}</p>
        <button v-if="canEdit" class="btn-primary" :disabled="!sites.length" @click="create()"><Plus class="h-4 w-4" /> {{ $t('Gebäude') }}</button>
      </div>
      <p v-if="!sites.length" class="text-sm text-amber-400">{{ $t('Zuerst in der Übersicht einen Standort anlegen.') }}</p>

      <form v-if="form" class="card grid gap-3 md:grid-cols-3" @submit.prevent="save">
        <div>
          <label class="label">{{ $t('Typ') }}</label>
          <select v-model="form.type" class="input" :disabled="!!form.id">
            <option v-for="(text, key) in meta?.location_types" :key="key" :value="key">{{ text }}</option>
          </select>
        </div>
        <div>
          <label class="label">{{ $t('Name') }}</label>
          <input v-model="form.name" class="input" placeholder="z. B. 1.04" required />
        </div>
        <div>
          <label class="label">{{ $t('Standort') }}</label>
          <select v-model="form.site_id" class="input" required>
            <option v-for="s in sites" :key="s.id" :value="s.id">{{ s.name }}</option>
          </select>
        </div>
        <div v-if="form.type !== 'building'" class="md:col-span-2">
          <label class="label">{{ $t('Liegt in') }}</label>
          <select v-model="form.parent_id" class="input">
            <option :value="null">{{ $t('– direkt am Standort –') }}</option>
            <option v-for="p in parentOptions" :key="p.id" :value="p.id">{{ p.path }}</option>
          </select>
        </div>
        <div v-if="form.type === 'rack'" class="flex gap-2">
          <div><label class="label">{{ $t('Höhe (HE)') }}</label><input v-model.number="form.rack_units" type="number" min="1" max="60" class="input" /></div>
          <div><label class="label">{{ $t('Traglast kg') }}</label><input v-model.number="form.max_load_kg" type="number" min="0" class="input" /></div>
        </div>
        <div v-if="form.type === 'room'">
          <label class="label">{{ $t('Fläche m²') }}</label><input v-model.number="form.floor_area_m2" type="number" min="0" step="0.1" class="input" />
        </div>
        <div v-if="['room', 'rack'].includes(form.type)" class="flex gap-2">
          <div><label class="label">{{ $t('Breite cm') }}</label><input v-model.number="form.width_cm" type="number" min="1" class="input" :placeholder="form.type === 'rack' ? '60' : ''" /></div>
          <div><label class="label">{{ $t('Tiefe cm') }}</label><input v-model.number="form.depth_cm" type="number" min="1" class="input" :placeholder="form.type === 'rack' ? '100' : ''" /></div>
        </div>
        <div v-if="form.type === 'rack'" class="flex gap-2" :title="$t('Lage der linken vorderen Ecke im Raum, Drehung im Uhrzeigersinn (0 = Front nach vorn)')">
          <div><label class="label">{{ $t('Lage x cm') }}</label><input v-model.number="form.pos_x_cm" type="number" class="input" /></div>
          <div><label class="label">{{ $t('Lage y cm') }}</label><input v-model.number="form.pos_y_cm" type="number" class="input" /></div>
          <div><label class="label">{{ $t('Drehung °') }}</label><select v-model.number="form.rotation" class="input"><option :value="null">0</option><option v-for="r in [90, 180, 270]" :key="r" :value="r">{{ r }}</option></select></div>
        </div>
        <CustomFieldInputs :fields="customFields" :values="form.custom" />
        <textarea v-model="form.description" class="input md:col-span-3" rows="2" :placeholder="$t('Beschreibung')" />
        <div class="flex justify-end gap-2 md:col-span-3">
          <button type="button" class="btn-secondary" @click="form = null">{{ $t('Abbrechen') }}</button>
          <button class="btn-primary">{{ $t('Speichern') }}</button>
        </div>
      </form>

      <div class="card divide-y divide-gray-800 p-0">
        <template v-for="l in locations" :key="l.id">
          <div class="flex items-center justify-between gap-2 px-4 py-2 hover:bg-gray-900/50">
            <div class="flex min-w-0 items-center gap-2" :style="{ paddingLeft: `${depth(l) * 1.25}rem` }">
              <component :is="ICONS[l.type]" class="h-4 w-4 shrink-0 text-gray-500" />
              <RouterLink :to="{ name: 'customer-devices', params: { id }, query: { location_id: l.id } }" class="truncate hover:text-blue-400">{{ l.name }}</RouterLink>
              <span class="text-xs text-gray-500">{{ meta?.location_types?.[l.type] }}<template v-if="l.rack_units"> {{ $t('· {rack_units} HE', { rack_units: l.rack_units }) }}</template></span>
              <span v-if="l.devices_count" class="rounded bg-gray-800 px-1.5 text-xs text-gray-400">{{ $t('{devices_count} Geräte', { devices_count: l.devices_count }) }}</span>
              <span v-if="customSummary(l)" class="hidden truncate text-xs text-gray-500 md:inline">{{ customSummary(l) }}</span>
            </div>
            <div class="flex shrink-0 gap-1">
              <RouterLink v-if="['room', 'rack'].includes(l.type)" :to="{ name: 'location-3d', params: { id: l.id } }" class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-white" :title="$t('3D-Ansicht')" :aria-label="$t('3D-Ansicht')"><Box class="h-4 w-4" /></RouterLink>
              <button
                v-if="l.type === 'rack'"
                class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-white"
                :class="rackOf === l.id ? 'bg-gray-800 text-white' : ''"
                :title="$t('Rack-Ansicht')" :aria-label="$t('Rack-Ansicht')"
                @click="rackOf = rackOf === l.id ? null : l.id"
              >
                <Rows3 class="h-4 w-4" />
              </button>
              <button
                class="flex items-center gap-1 rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-white"
                :class="attachmentsOf === l.id ? 'bg-gray-800 text-white' : ''"
                :title="$t('Anhänge (Fotos, Pläne)')"
                @click="attachmentsOf = attachmentsOf === l.id ? null : l.id"
              >
                <Paperclip class="h-4 w-4" /><span v-if="l.attachments_count" class="text-xs">{{ l.attachments_count }}</span>
              </button>
              <template v-if="canEdit">
                <button v-if="l.type !== 'rack'" class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-white" :title="$t('Darin anlegen')" :aria-label="$t('Darin anlegen')" @click="create(l)"><Plus class="h-4 w-4" /></button>
                <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-amber-400" :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')" @click="edit(l)"><Pencil class="h-4 w-4" /></button>
                <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-red-400" :title="$t('Löschen')" :aria-label="$t('Löschen')" @click="remove(l)"><Trash2 class="h-4 w-4" /></button>
              </template>
            </div>
          </div>
          <div v-if="rackOf === l.id" class="bg-gray-950/40 px-4 py-3">
            <div class="max-w-xl"><RackElevation :rack-id="l.id" /></div>
          </div>
          <div v-if="attachmentsOf === l.id" class="bg-gray-950/40 px-4 py-3">
            <AttachmentsPanel kind="locations" :id="l.id" @count="(n) => (l.attachments_count = n)" />
          </div>
        </template>
        <p v-if="!locations.length" class="px-4 py-3 text-sm text-gray-500">{{ $t('Noch keine Orte.') }}</p>
      </div>
    </div>
  </div>
</template>
