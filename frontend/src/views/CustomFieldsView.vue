<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ListPlus, Pencil, Plus, Trash2 } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { forgetCustomFields } from '../utils/customFields'
import ErrorBox from '../components/ErrorBox.vue'
import { t } from '../i18n'

// Eigene Felder (#59): global für alle Kunden oder nur für einen Kunden
const route = useRoute()
const router = useRouter()
const customers = ref([])
const customerId = ref(route.query.customer || '')
const fields = ref([])
const entities = ref({})
const types = ref({})
const can = ref({})
const error = ref('')
const form = ref(null)

const scopeLabel = (f) => (f.scope === 'global' ? t('alle Kunden') : customers.value.find((c) => c.id === f.customer_id)?.name || t('Kunde'))
const grouped = computed(() => Object.keys(entities.value).map((e) => ({ entity: e, label: entities.value[e], fields: fields.value.filter((f) => f.entity === e) })))
const canCreate = computed(() => (customerId.value ? can.value.manage_customer : can.value.manage_global))
const canManage = (f) => (f.scope === 'global' ? can.value.manage_global : can.value.manage_customer)

async function load() {
  error.value = ''
  router.replace({ query: { customer: customerId.value || undefined } })
  try {
    const { data } = await api.get('/api/v1/custom-fields', { params: { customer_id: customerId.value || undefined } })
    fields.value = data.data
    entities.value = data.entities
    types.value = data.types
    can.value = data.can
  } catch (e) {
    error.value = errorMessage(e)
  }
}
watch(customerId, () => { form.value = null; load() })

function create(entity = 'device') {
  form.value = { id: null, entity, key: '', label: '', type: 'text', options: '', required: false, show_in_list: false, sort: 0, description: '' }
}
function edit(f) {
  form.value = { ...f, options: (f.options || []).join('\n'), description: f.description || '' }
}
// Schlüssel aus der Bezeichnung vorschlagen, solange er nicht von Hand geändert wurde
watch(() => form.value?.label, (label, old) => {
  const f = form.value
  if (!f || f.id) return
  const slug = (t) => (t || '').toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss').replace(/[^a-z0-9]+/g, '_').replace(/^[^a-z]+|_+$/g, '').slice(0, 50)
  if (!f.key || f.key === slug(old)) f.key = slug(label)
})

async function save() {
  error.value = ''
  const f = form.value
  const payload = {
    label: f.label, required: f.required, show_in_list: f.show_in_list, sort: Number(f.sort) || 0, description: f.description || null,
    options: f.type === 'select' ? f.options.split('\n').map((o) => o.trim()).filter(Boolean) : undefined,
  }
  try {
    if (f.id) await api.patch(`/api/v1/custom-fields/${f.id}`, payload)
    else await api.post('/api/v1/custom-fields', { ...payload, entity: f.entity, key: f.key, type: f.type, customer_id: customerId.value || null })
    form.value = null
    forgetCustomFields()
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function remove(f) {
  if (!confirm(t('Feld „{label}“ löschen? Alle gespeicherten Werte dieses Felds gehen dabei verloren.', { label: f.label }))) return
  try {
    await api.delete(`/api/v1/custom-fields/${f.id}`)
    forgetCustomFields()
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(async () => {
  load()
  try {
    customers.value = (await api.get('/api/v1/customers', { params: { per_page: 200 } })).data.data
  } catch {
    /* Auswahl bleibt leer */
  }
})
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="flex items-center gap-2 text-2xl font-semibold"><ListPlus class="h-6 w-6 text-blue-500" /> {{ $t('Eigene Felder') }}</h1>
      <div class="flex flex-wrap gap-2">
        <select v-model="customerId" class="input w-auto max-w-72">
          <option value="">{{ $t('Global (alle Kunden)') }}</option>
          <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
        <button v-if="canCreate" class="btn-secondary" @click="create()"><Plus class="h-4 w-4" /> {{ $t('Feld') }}</button>
      </div>
    </div>
    <p class="text-sm text-gray-400">
      {{ $t('Zusätzliche Angaben an Geräten, Orten, Ports und Kabeln, z. B. Kostenstelle, Wartungsvertrag oder Dosen-Nr. Globale Felder gelten für alle Kunden, kundeneigene nur für den gewählten Kunden. Die Werte sind durchsuchbar und erscheinen im Export als Spalte') }} <code class="text-gray-300">custom.&lt;schlüssel&gt;</code>.
    </p>
    <ErrorBox :message="error" />

    <form v-if="form" class="card grid gap-3 md:grid-cols-4" @submit.prevent="save">
      <div>
        <label class="label">{{ $t('Objektart') }}</label>
        <select v-model="form.entity" class="input" :disabled="!!form.id"><option v-for="(text, key) in entities" :key="key" :value="key">{{ text }}</option></select>
      </div>
      <div><label class="label">{{ $t('Bezeichnung') }}</label><input v-model="form.label" class="input" required maxlength="100" :placeholder="$t('z. B. Wartung bis')" /></div>
      <div>
        <label class="label">{{ $t('Schlüssel') }}</label>
        <input v-model="form.key" class="input font-mono" required pattern="[a-z][a-z0-9_]{0,49}" :disabled="!!form.id" :title="$t('Kleinbuchstaben, Ziffern, Unterstrich; für API und Export')" />
      </div>
      <div>
        <label class="label">{{ $t('Typ') }}</label>
        <select v-model="form.type" class="input" :disabled="!!form.id"><option v-for="(text, key) in types" :key="key" :value="key">{{ text }}</option></select>
      </div>
      <div v-if="form.type === 'select'" class="md:col-span-2">
        <label class="label">{{ $t('Auswahlwerte (je Zeile einer)') }}</label>
        <textarea v-model="form.options" class="input" rows="3" required />
      </div>
      <div :class="form.type === 'select' ? 'md:col-span-2' : 'md:col-span-3'"><label class="label">{{ $t('Hinweis') }}</label><input v-model="form.description" class="input" maxlength="500" :placeholder="$t('Erklärung im Formular (optional)')" /></div>
      <div><label class="label">{{ $t('Reihenfolge') }}</label><input v-model.number="form.sort" type="number" min="0" class="input" /></div>
      <div class="flex flex-wrap items-center gap-4 text-sm text-gray-300 md:col-span-4">
        <label class="flex items-center gap-2"><input v-model="form.required" type="checkbox" /> {{ $t('Pflichtfeld') }}</label>
        <label v-if="form.entity === 'device'" class="flex items-center gap-2"><input v-model="form.show_in_list" type="checkbox" /> {{ $t('In der Geräteliste als Spalte zeigen') }}</label>
        <span v-if="form.id" class="text-xs text-gray-500">{{ $t('Objektart, Schlüssel und Typ sind nach dem Anlegen fest.') }}</span>
      </div>
      <div class="flex justify-end gap-2 md:col-span-4">
        <button type="button" class="btn-secondary" @click="form = null">{{ $t('Abbrechen') }}</button>
        <button class="btn-primary">{{ $t('Speichern') }}</button>
      </div>
    </form>

    <div v-for="g in grouped" :key="g.entity" class="space-y-2">
      <h2 class="text-lg font-semibold">{{ g.label }}</h2>
      <div class="card overflow-x-auto p-0">
        <table class="w-full text-sm">
          <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Bezeichnung') }}</th><th class="px-4 py-2">{{ $t('Schlüssel') }}</th><th class="px-4 py-2">{{ $t('Typ') }}</th><th class="px-4 py-2">{{ $t('Gilt für') }}</th><th class="px-4 py-2">{{ $t('Optionen') }}</th><th></th></tr></thead>
          <tbody class="divide-y divide-gray-800">
            <tr v-for="f in g.fields" :key="f.id">
              <td class="px-4 py-2 font-medium">{{ f.label }}<div v-if="f.description" class="text-xs font-normal text-gray-500">{{ f.description }}</div></td>
              <td class="px-4 py-2 font-mono text-xs text-gray-400">{{ f.key }}</td>
              <td class="px-4 py-2 text-gray-400">{{ types[f.type] }}<template v-if="f.type === 'select'">: {{ f.options.join(', ') }}</template></td>
              <td class="px-4 py-2 text-gray-400">{{ scopeLabel(f) }}</td>
              <td class="px-4 py-2 text-xs text-gray-400">{{ [f.required && $t('Pflicht'), f.show_in_list && $t('Listenspalte')].filter(Boolean).join(' · ') || '–' }}</td>
              <td class="whitespace-nowrap px-4 py-2 text-right">
                <template v-if="canManage(f)">
                  <button class="mr-2 text-gray-500 hover:text-white" :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')" @click="edit(f)"><Pencil class="h-4 w-4" /></button>
                  <button class="text-gray-500 hover:text-red-400" :title="$t('Löschen')" :aria-label="$t('Löschen')" @click="remove(f)"><Trash2 class="h-4 w-4" /></button>
                </template>
              </td>
            </tr>
            <tr v-if="!g.fields.length"><td colspan="6" class="px-4 py-2 text-gray-500">{{ $t('Keine Felder.') }} <button v-if="canCreate" class="text-blue-400 hover:text-blue-300" @click="create(g.entity)">{{ $t('Anlegen') }}</button></td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>
