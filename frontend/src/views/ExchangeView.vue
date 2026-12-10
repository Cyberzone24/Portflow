<script setup>
import { computed, onMounted, ref } from 'vue'
import { Download, FileJson, FileSpreadsheet, Upload } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const auth = useAuthStore()
const canImport = computed(() => auth.can('network.write'))

const schema = ref([])
const error = ref('')
const entity = ref('')
const file = ref(null)
const fileInput = ref(null)
const result = ref(null)
const busy = ref(false)
const onlyErrors = ref(true)
const showColumns = ref(false)

const ACTIONS = { created: t('neu'), updated: t('geändert'), unchanged: t('unverändert'), error: t('Fehler') }
const labels = computed(() => Object.fromEntries(schema.value.map((e) => [e.entity, e.label])))
const selected = computed(() => schema.value.find((e) => e.entity === entity.value))
const isJson = computed(() => file.value?.name?.toLowerCase().endsWith('.json'))
const rows = computed(() => (result.value?.rows || []).filter((r) => !onlyErrors.value || r.action === 'error'))
const exportUrl = (params) => `/api/v1/customers/${props.id}/export?${new URLSearchParams(params)}`

onMounted(async () => {
  try {
    schema.value = (await api.get('/api/v1/network/exchange-schema')).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
})

function pick(e) {
  file.value = e.target.files[0] || null
  result.value = null
}

// Vorlage: Kopfzeile und Beispielzeile wie der Export (Semikolon, UTF-8 mit BOM)
function template(e) {
  const cell = (v) => (/[;"\n]/.test(v) ? `"${v.replaceAll('"', '""')}"` : v)
  const csv = '﻿' + [Object.keys(e.example), Object.values(e.example)].map((r) => r.map((v) => cell(String(v ?? ''))).join(';')).join('\r\n') + '\r\n'
  const a = document.createElement('a')
  a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }))
  a.download = `portflow-vorlage-${e.entity}.csv`
  a.click()
  URL.revokeObjectURL(a.href)
}

async function run(apply) {
  error.value = ''
  busy.value = true
  const form = new FormData()
  form.append('file', file.value)
  if (entity.value) form.append('entity', entity.value)
  form.append('apply', apply ? '1' : '0')
  try {
    result.value = (await api.post(`/api/v1/customers/${props.id}/import`, form, { headers: { 'Content-Type': 'multipart/form-data' } })).data.data
    if (result.value.applied) {
      file.value = null
      if (fileInput.value) fileInput.value.value = ''
    }
  } catch (e) {
    if (e.response?.status === 422 && e.response.data?.data) result.value = e.response.data.data
    else error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-6">
      <ErrorBox :message="error" />

      <div class="card space-y-3">
        <h2 class="flex items-center gap-2 text-lg font-semibold"><Download class="h-5 w-5 text-blue-500" /> {{ $t('Export') }}</h2>
        <p class="text-sm text-gray-400">{{ $t('Verweise stehen als Namen in der Datei (Ortspfad, Gerätename, Portname, VLAN-ID). Eine exportierte Datei lässt sich bearbeiten und wieder importieren, auch in einen anderen Kunden.') }}</p>
        <div class="flex flex-wrap gap-2">
          <a :href="exportUrl({ format: 'json' })" class="btn-primary"><FileJson class="h-4 w-4" /> {{ $t('Alles als JSON') }}</a>
          <a v-for="e in schema" :key="e.entity" :href="exportUrl({ format: 'csv', entity: e.entity })" class="btn-secondary"><FileSpreadsheet class="h-4 w-4" /> {{ e.label }}</a>
        </div>
      </div>

      <div v-if="canImport" class="card space-y-4">
        <h2 class="flex items-center gap-2 text-lg font-semibold"><Upload class="h-5 w-5 text-blue-500" /> {{ $t('Import') }}</h2>
        <p class="text-sm text-gray-400">
          {{ $t('Erst Vorschau, dann übernehmen. Zeilen werden über') }} <code>id</code> {{ $t('oder den Namen gefunden und aktualisiert, sonst angelegt; gelöscht wird nichts. Nur vorhandene Spalten werden übernommen, eine leere Zelle leert das Feld. Enthält eine Zeile einen Fehler, wird nichts gespeichert.') }}
        </p>
        <div class="grid gap-3 md:grid-cols-3">
          <div>
            <label class="label">{{ $t('Datei (CSV oder JSON)') }}</label>
            <input ref="fileInput" type="file" accept=".csv,.json,.txt,text/csv,application/json" class="input" @change="pick" />
          </div>
          <div>
            <label class="label">{{ $t('Bereich') }}</label>
            <select v-model="entity" class="input" @change="result = null">
              <option value="">{{ isJson ? $t('Alle Bereiche aus der JSON-Datei') : $t('– bei CSV wählen –') }}</option>
              <option v-for="e in schema" :key="e.entity" :value="e.entity">{{ e.label }}</option>
            </select>
          </div>
          <div class="flex items-end gap-2">
            <button class="btn-secondary" :disabled="!file || busy || (!isJson && !entity)" @click="run(false)">{{ $t('Vorschau') }}</button>
            <button class="btn-primary" :disabled="!file || busy || !result || result.applied || result.errors > 0" :title="$t('Erst Vorschau ohne Fehler')" @click="run(true)">{{ $t('Übernehmen') }}</button>
          </div>
        </div>
        <div v-if="selected" class="text-sm">
          <button class="text-blue-400 hover:text-blue-300" @click="showColumns = !showColumns">{{ showColumns ? $t('Spalten ausblenden') : $t('Spalten für {name}', { name: selected.label }) }}</button>
          <span class="text-gray-600"> · </span>
          <button class="text-blue-400 hover:text-blue-300" @click="template(selected)">{{ $t('Vorlage herunterladen') }}</button>
          <table v-if="showColumns" class="mt-2 w-full text-sm">
            <tr v-for="c in selected.columns" :key="c.name" class="border-b border-gray-800">
              <td class="py-1 pr-4 font-mono text-xs text-gray-300">{{ c.name }}</td>
              <td class="py-1 text-gray-400">{{ c.description }}</td>
            </tr>
          </table>
        </div>

        <div v-if="result" class="space-y-3">
          <p v-if="result.applied" class="text-sm text-green-400">{{ $t('Übernommen.') }}</p>
          <p v-else-if="result.errors" class="text-sm text-red-400">{{ $tn('{n} Zeile hat Fehler. Nichts gespeichert; Datei korrigieren und erneut prüfen.', '{n} Zeilen haben Fehler. Nichts gespeichert; Datei korrigieren und erneut prüfen.', result.errors) }}</p>
          <p v-else class="text-sm text-gray-300">{{ $t('Vorschau ohne Fehler. Noch nichts gespeichert.') }}</p>
          <table class="text-sm">
            <thead class="table-head"><tr><th class="py-1 pr-6">{{ $t('Bereich') }}</th><th v-for="(l, k) in ACTIONS" :key="k" class="py-1 pr-6 text-right">{{ l }}</th></tr></thead>
            <tbody>
              <tr v-for="(s, e) in result.summary" :key="e">
                <td class="py-1 pr-6 text-gray-300">{{ labels[e] || e }}</td>
                <td class="py-1 pr-6 text-right text-green-400">{{ s.created }}</td>
                <td class="py-1 pr-6 text-right text-amber-400">{{ s.updated }}</td>
                <td class="py-1 pr-6 text-right text-gray-500">{{ s.unchanged }}</td>
                <td class="py-1 pr-6 text-right" :class="s.errors ? 'text-red-400' : 'text-gray-500'">{{ s.errors }}</td>
              </tr>
            </tbody>
          </table>
          <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="onlyErrors" type="checkbox" /> {{ $t('nur Fehler') }}</label>
          <div class="max-h-96 overflow-y-auto rounded-lg border border-gray-800">
            <table class="w-full text-sm">
              <thead class="table-head sticky top-0 bg-gray-950"><tr><th class="px-3 py-2">{{ $t('Bereich') }}</th><th class="px-3 py-2">{{ $t('Zeile') }}</th><th class="px-3 py-2">{{ $t('Eintrag') }}</th><th class="px-3 py-2">{{ $t('Ergebnis') }}</th></tr></thead>
              <tbody class="divide-y divide-gray-800">
                <tr v-for="r in rows" :key="`${r.entity}-${r.line}`">
                  <td class="px-3 py-1.5 text-gray-400">{{ labels[r.entity] || r.entity }}</td>
                  <td class="px-3 py-1.5 text-gray-500">{{ r.line }}</td>
                  <td class="px-3 py-1.5">{{ r.label || '–' }}</td>
                  <td class="px-3 py-1.5">
                    <span :class="{ error: 'text-red-400', created: 'text-green-400', updated: 'text-amber-400', unchanged: 'text-gray-500' }[r.action]">{{ ACTIONS[r.action] }}</span>
                    <span v-if="r.changes?.length" class="text-xs text-gray-500"> ({{ r.changes.join(', ') }})</span>
                    <div v-for="m in r.errors" :key="m" class="text-xs text-red-400">{{ m }}</div>
                  </td>
                </tr>
                <tr v-if="!rows.length"><td colspan="4" class="px-3 py-2 text-gray-500">{{ onlyErrors ? $t('Keine Fehler.') : $t('Keine Zeilen.') }}</td></tr>
              </tbody>
            </table>
          </div>
          <p v-if="result.rows_truncated" class="text-xs text-gray-500">{{ $t('Liste gekürzt; Fehler stehen vorne.') }}</p>
        </div>
      </div>
    </div>
  </div>
</template>
