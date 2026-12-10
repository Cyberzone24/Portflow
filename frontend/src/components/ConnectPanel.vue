<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { Cable, Search, X } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useNetworkMeta } from '../utils/network'
import CustomFieldInputs from './CustomFieldInputs.vue'
import { customForm, customPayload, fieldsFor } from '../utils/customFields'
import { t } from '../i18n'

// Neue Verbindung von einem Port aus: Vorschläge in der Nähe oder Gerät/Port frei wählen
const props = defineProps({ port: { type: Object, required: true }, customerId: { type: String, required: true } })
const emit = defineEmits(['done', 'cancel'])
const meta = useNetworkMeta()
const cableFields = computed(() => fieldsFor(props.customerId, 'connection'))

const suggestions = ref(null)
const target = ref(null) // { port_id, label }
const search = ref('')
const found = ref([])
const pickDevice = ref(null)
const form = ref({ actual: true, expected: true, cable_name: '', cable_type: '', length_m: null, custom: {} })
const error = ref('')
const conflicts = ref(null)
const busy = ref(false)

onMounted(async () => {
  form.value.cable_type = meta.value?.default_cable_type || ''
  form.value.custom = customForm(cableFields.value, {})
  try {
    suggestions.value = (await api.get(`/api/v1/ports/${props.port.id}/suggestions`)).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
})
watch(meta, (m) => { if (m && !form.value.cable_type) form.value.cable_type = m.default_cable_type || '' })

let timer
watch(search, (q) => {
  clearTimeout(timer)
  if (q.trim().length < 2) { found.value = []; return }
  timer = setTimeout(async () => {
    try {
      found.value = (await api.get(`/api/v1/customers/${props.customerId}/devices`, { params: { search: q, per_page: 15 } })).data.data
    } catch (e) {
      error.value = errorMessage(e)
    }
  }, 250)
})
async function chooseDevice(d) {
  try {
    pickDevice.value = (await api.get(`/api/v1/devices/${d.id}`)).data.data
    found.value = []
    search.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  }
}
function choose(device, port) {
  target.value = { port_id: port.id, label: `${device.name} · ${port.name}` }
  conflicts.value = null
}

async function save(replace = false) {
  error.value = ''
  busy.value = true
  const f = form.value
  const a = props.port.id
  const b = target.value.port_id
  try {
    await api.post(`/api/v1/customers/${props.customerId}/connections`, {
      port_a_id: f.actual ? a : null, port_b_id: f.actual ? b : null,
      expected_port_a_id: f.expected ? a : null, expected_port_b_id: f.expected ? b : null,
      cable_name: f.cable_name || null, cable_type: f.cable_type || null, length_m: f.length_m || null, replace,
      custom: cableFields.value.length ? customPayload(cableFields.value, f.custom) : undefined,
    })
    emit('done')
  } catch (e) {
    if (e.response?.status === 409) conflicts.value = e.response.data.conflicts
    else error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
const describe = (c) => [c.a || c.expected_a, c.b || c.expected_b].map((p) => (p ? `${p.device.name} · ${p.name}` : t('offen'))).join(' ↔ ')
</script>

<template>
  <div class="space-y-3 rounded-lg border border-gray-800 p-3">
    <div class="flex items-center justify-between">
      <div class="flex items-center gap-2 font-medium"><Cable class="h-4 w-4 text-blue-500" /> {{ $t('{name} verbinden mit …', { name: port.name }) }}</div>
      <button class="text-gray-500 hover:text-white" :title="$t('Abbrechen')" :aria-label="$t('Abbrechen')" @click="emit('cancel')"><X class="h-4 w-4" /></button>
    </div>
    <p v-if="error" class="text-sm text-red-400">{{ error }}</p>

    <template v-if="!target">
      <div v-if="suggestions === null" class="text-sm text-gray-500">{{ $t('Suche freie Ports in der Nähe …') }}</div>
      <div v-else-if="suggestions.length" class="space-y-2">
        <div class="label">{{ $t('Vorschläge (freie Ports, nächste zuerst)') }}</div>
        <div v-for="s in suggestions" :key="s.device.id" class="text-sm">
          <span class="font-medium">{{ s.device.name }}</span>
          <span class="text-xs text-gray-500"> · {{ meta?.device_types?.[s.device.type] || s.device.type }} · {{ s.near }}<template v-if="s.device.location"> ({{ s.device.location }})</template></span>
          <div class="mt-1 flex flex-wrap gap-1">
            <button v-for="p in s.ports" :key="p.id" class="rounded border border-gray-800 px-2 py-0.5 text-xs hover:border-blue-500 hover:text-white" :class="p.half_used ? 'text-amber-300' : 'text-gray-300'" :title="p.half_used ? $t('Andere Seite schon verbunden (Durchreiche)') : $t('frei')" @click="choose(s.device, p)">{{ p.name }}</button>
          </div>
        </div>
      </div>
      <p v-else class="text-sm text-gray-500">{{ $t('Keine freien passenden Ports in der Nähe.') }}</p>

      <div>
        <div class="label">{{ $t('Oder Gerät suchen') }}</div>
        <div class="relative md:w-1/2">
          <Search class="absolute left-3 top-2.5 h-4 w-4 text-gray-500" />
          <input v-model="search" class="input pl-9" :placeholder="$t('Name, Modell, MAC, IP')" />
          <div v-if="found.length" class="absolute z-10 mt-1 w-full rounded-lg border border-gray-800 bg-gray-950 py-1 shadow-xl">
            <button v-for="d in found.filter((d) => d.id !== port.device_id)" :key="d.id" class="block w-full px-3 py-1 text-left text-sm hover:bg-gray-900" @click="chooseDevice(d)">
              {{ d.name }} <span class="text-xs text-gray-500">{{ d.location?.path || '' }}</span>
            </button>
          </div>
        </div>
        <div v-if="pickDevice" class="mt-2 text-sm">
          <span class="font-medium">{{ pickDevice.name }}</span>
          <div class="mt-1 flex flex-wrap gap-1">
            <button v-for="p in pickDevice.ports" :key="p.id" class="rounded border border-gray-800 px-2 py-0.5 text-xs hover:border-blue-500 hover:text-white" :class="p.links?.length ? 'text-gray-500' : 'text-gray-300'" :title="p.links?.length ? $t('schon verbunden') : $t('frei')" @click="choose(pickDevice, p)">{{ p.name }}</button>
          </div>
        </div>
      </div>
    </template>

    <form v-else class="space-y-3" @submit.prevent="save(false)">
      <div class="text-sm">{{ port.name }} ↔ <span class="font-medium">{{ target.label }}</span> <button type="button" class="ml-2 text-xs text-blue-400 hover:text-blue-300" @click="target = null">{{ $t('ändern') }}</button></div>
      <div class="grid gap-3 md:grid-cols-4">
        <div><label class="label">{{ $t('Kabel') }}</label><input v-model="form.cable_name" class="input" :placeholder="$t('Bezeichnung')" /></div>
        <div><label class="label">{{ $t('Kabeltyp') }}</label><input v-model="form.cable_type" class="input" /></div>
        <div><label class="label">{{ $t('Länge (m)') }}</label><input v-model.number="form.length_m" type="number" min="0" step="0.5" class="input" /></div>
        <div class="flex flex-col justify-end gap-1 pb-1 text-sm text-gray-300">
          <label class="flex items-center gap-2" :title="$t('Dokumentiert, wie es sein soll')"><input v-model="form.expected" type="checkbox" /> {{ $t('Soll') }}</label>
          <label class="flex items-center gap-2" :title="$t('So ist es tatsächlich gesteckt')"><input v-model="form.actual" type="checkbox" /> {{ $t('Ist') }}</label>
        </div>
        <CustomFieldInputs :fields="cableFields" :values="form.custom" />
      </div>
      <div v-if="conflicts" class="rounded-lg border border-amber-800 bg-amber-900/20 p-3 text-sm">
        <div class="text-amber-300">{{ $t('Am Port besteht schon eine Verbindung:') }}</div>
        <div v-for="c in conflicts" :key="c.id" class="text-gray-300">{{ describe(c) }}</div>
        <button type="button" class="btn-danger mt-2" :disabled="busy" @click="save(true)">{{ $t('Ersetzen') }}</button>
      </div>
      <div class="flex justify-end gap-2">
        <button type="button" class="btn-secondary" @click="emit('cancel')">{{ $t('Abbrechen') }}</button>
        <button class="btn-primary" :disabled="busy || (!form.actual && !form.expected)">{{ $t('Verbinden') }}</button>
      </div>
    </form>
  </div>
</template>
