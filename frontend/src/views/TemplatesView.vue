<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { Copy, Pencil, Plus, Trash2 } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import { useNetworkMeta } from '../utils/network'
import ErrorBox from '../components/ErrorBox.vue'
import { t } from '../i18n'

const auth = useAuthStore()
const meta = useNetworkMeta()
const canEdit = computed(() => auth.can('network.write'))
const templates = ref([])
const error = ref('')
const form = ref(null)
const open = ref(null)

async function load() {
  try {
    templates.value = (await api.get('/api/v1/device-templates')).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
const presetFor = (type) => (meta.value?.default_ports?.[type] || []).map((g) => ({ count: g.count, prefix: g.prefix ?? '', start: g.start ?? 1, pad: g.pad ?? 0, type: g.type || 'rj45' }))
function create() {
  form.value = { id: null, name: '', type: 'switch', manufacturer: '', model: '', rack_units: 1, weight_kg: null, description: '', groups: presetFor('switch') }
}
function edit(t) {
  form.value = { id: t.id, name: t.name, type: t.type, manufacturer: t.manufacturer || '', model: t.model || '', rack_units: t.rack_units, weight_kg: t.weight_kg, description: t.description || '' }
}
watch(() => form.value?.type, (t, old) => { if (form.value && !form.value.id && old && t !== old) form.value.groups = presetFor(t) })

async function save() {
  error.value = ''
  const f = form.value
  const payload = { name: f.name, type: f.type, manufacturer: f.manufacturer || null, model: f.model || null, rack_units: f.rack_units || null, weight_kg: f.weight_kg || null, description: f.description || null }
  try {
    if (f.id) await api.patch(`/api/v1/device-templates/${f.id}`, payload)
    else await api.post('/api/v1/device-templates', { ...payload, port_groups: f.groups.filter((g) => g.count > 0) })
    form.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function remove(item) {
  if (!confirm(t('Vorlage „{name}“ löschen? Bestehende Geräte bleiben unverändert.', { name: item.name }))) return
  try {
    await api.delete(`/api/v1/device-templates/${item.id}`)
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="flex items-center gap-2 text-2xl font-semibold"><Copy class="h-6 w-6 text-blue-500" /> {{ $t('Gerätevorlagen') }}</h1>
      <button v-if="canEdit" class="btn-secondary" @click="create"><Plus class="h-4 w-4" /> {{ $t('Vorlage') }}</button>
    </div>
    <p class="text-sm text-gray-400">{{ $t('Vorlagen gelten für alle Kunden. Beim Anlegen eines Geräts übernehmen sie Typ, Modell, Höhe und Ports. Ein bestehendes Gerät wird über „Als Vorlage“ in der Geräteansicht zur Vorlage.') }}</p>
    <ErrorBox :message="error" />

    <form v-if="form" class="card space-y-3" @submit.prevent="save">
      <div class="grid gap-3 md:grid-cols-3">
        <div><label class="label">{{ $t('Name') }}</label><input v-model="form.name" class="input" required :placeholder="$t('z. B. Huawei S5735-L24P4X')" /></div>
        <div><label class="label">{{ $t('Typ') }}</label><select v-model="form.type" class="input"><option v-for="(text, key) in meta?.device_types" :key="key" :value="key">{{ text }}</option></select></div>
        <div><label class="label">{{ $t('Hersteller') }}</label><input v-model="form.manufacturer" class="input" /></div>
        <div><label class="label">{{ $t('Modell') }}</label><input v-model="form.model" class="input" /></div>
        <div><label class="label">{{ $t('Höhe (HE)') }}</label><input v-model.number="form.rack_units" type="number" min="1" max="60" class="input" /></div>
        <div><label class="label">{{ $t('Gewicht (kg)') }}</label><input v-model.number="form.weight_kg" type="number" min="0" step="0.1" class="input" /></div>
      </div>
      <div v-if="!form.id">
        <label class="label">{{ $t('Ports') }}</label>
        <div v-for="(g, i) in form.groups" :key="i" class="mb-2 flex flex-wrap items-center gap-2 text-sm">
          <input v-model.number="g.count" type="number" min="0" max="512" class="input w-20" :title="$t('Anzahl')" />
          <span class="text-gray-500">{{ $t('× Präfix') }}</span><input v-model="g.prefix" class="input w-32" />
          <span class="text-gray-500">{{ $t('ab') }}</span><input v-model.number="g.start" type="number" min="0" class="input w-20" />
          <span class="text-gray-500">{{ $t('Stellen') }}</span><input v-model.number="g.pad" type="number" min="0" max="4" class="input w-16" />
          <select v-model="g.type" class="input w-auto"><option v-for="(text, key) in meta?.port_types" :key="key" :value="key">{{ text }}</option></select>
          <span class="text-xs text-gray-500">→ {{ g.prefix }}{{ String(g.start).padStart(g.pad || 0, '0') }} …</span>
          <button type="button" class="text-xs text-gray-500 hover:text-red-400" @click="form.groups.splice(i, 1)">{{ $t('entfernen') }}</button>
        </div>
        <button type="button" class="text-sm text-blue-400 hover:text-blue-300" @click="form.groups.push({ count: 4, prefix: 'SFP ', start: 1, pad: 0, type: 'sfp' })">{{ $t('+ weitere Portgruppe') }}</button>
      </div>
      <p v-else class="text-xs text-gray-500">{{ $t('Ports einer bestehenden Vorlage ändert man über ein Gerät: Gerät anpassen und erneut als Vorlage speichern.') }}</p>
      <textarea v-model="form.description" class="input" rows="2" :placeholder="$t('Beschreibung')" />
      <div class="flex justify-end gap-2">
        <button type="button" class="btn-secondary" @click="form = null">{{ $t('Abbrechen') }}</button>
        <button class="btn-primary">{{ $t('Speichern') }}</button>
      </div>
    </form>

    <div class="card overflow-x-auto p-0">
      <table class="w-full text-sm">
        <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Name') }}</th><th class="px-4 py-2">{{ $t('Typ') }}</th><th class="px-4 py-2">{{ $t('Hersteller / Modell') }}</th><th class="px-4 py-2">{{ $t('HE') }}</th><th class="px-4 py-2">{{ $t('Ports') }}</th><th></th></tr></thead>
        <tbody class="divide-y divide-gray-800">
          <template v-for="t in templates" :key="t.id">
            <tr class="cursor-pointer hover:bg-gray-900/50" @click="open = open === t.id ? null : t.id">
              <td class="px-4 py-2 font-medium">{{ t.name }}<div v-if="t.description" class="text-xs font-normal text-gray-500">{{ t.description }}</div></td>
              <td class="px-4 py-2 text-gray-400">{{ meta?.device_types?.[t.type] || t.type }}</td>
              <td class="px-4 py-2 text-gray-400">{{ [t.manufacturer, t.model].filter(Boolean).join(' ') || '–' }}</td>
              <td class="px-4 py-2 text-gray-400">{{ t.rack_units || '–' }}</td>
              <td class="px-4 py-2 text-gray-400">{{ t.ports_count }}</td>
              <td class="px-4 py-2 text-right" @click.stop>
                <template v-if="canEdit">
                  <button class="mr-2 text-gray-500 hover:text-white" :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')" @click="edit(t)"><Pencil class="h-4 w-4" /></button>
                  <button class="text-gray-500 hover:text-red-400" :title="$t('Löschen')" :aria-label="$t('Löschen')" @click="remove(t)"><Trash2 class="h-4 w-4" /></button>
                </template>
              </td>
            </tr>
            <tr v-if="open === t.id"><td colspan="6" class="px-4 pb-3 text-xs text-gray-400">{{ t.ports.map((p) => `${p.name} (${meta?.port_types?.[p.type] || p.type}${p.poe ? ', PoE' : ''})`).join(' · ') }}</td></tr>
          </template>
          <tr v-if="!templates.length"><td colspan="6" class="px-4 py-3 text-gray-500">{{ $t('Noch keine Vorlagen.') }}</td></tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
