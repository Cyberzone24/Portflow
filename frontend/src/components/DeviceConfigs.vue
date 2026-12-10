<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { Download, FileCode2, GitCompare, RefreshCw, X } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { formatDate } from '../utils/network'
import { t } from '../i18n'

// Konfigurationssicherung (#53): Versionen nur bei Änderung, Vergleich zweier Stände
const props = defineProps({ deviceId: { type: String, required: true } })
const route = useRoute()

const state = ref(null)
const hidden = ref(false)
const error = ref('')
const busy = ref(false)
const compare = ref({ from: '', to: '' })
const diff = ref(null)
const view = ref(null)
let timer = null

const versions = computed(() => state.value?.data || [])
const target = computed(() => state.value?.target)
const jobOpen = computed(() => ['queued', 'running'].includes(target.value?.job?.status))
const JOB = { queued: t('wartet auf Sensor'), running: t('läuft') }

async function load() {
  try {
    state.value = (await api.get(`/api/v1/devices/${props.deviceId}/configs`)).data
  } catch (e) {
    if (e.response?.status === 403) hidden.value = true
    else error.value = errorMessage(e)
    return
  }
  clearTimeout(timer)
  if (jobOpen.value) timer = setTimeout(load, 4000)
}

async function fetchNow() {
  error.value = ''
  busy.value = true
  try {
    await api.post(`/api/v1/devices/${props.deviceId}/configs/fetch`)
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function showDiff(toId, fromId = null) {
  error.value = ''
  view.value = null
  try {
    diff.value = (await api.get(`/api/v1/device-configs/${toId}/diff`, { params: fromId ? { against: fromId } : {} })).data.data
    compare.value = { from: diff.value.from.id, to: diff.value.to.id }
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function showConfig(id) {
  diff.value = null
  try {
    view.value = (await api.get(`/api/v1/device-configs/${id}`)).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

const label = (v) => `${formatDate(v.fetched_at)} · ${v.lines} Zeilen`
const download = (id, suffix = '') => `/api/v1/device-configs/${id}${suffix}`
const ROW = { '+': 'bg-green-950/60 text-green-200', '-': 'bg-red-950/60 text-red-200', ' ': 'text-gray-400' }

watch(() => [compare.value.from, compare.value.to], ([from, to]) => {
  if (diff.value && from && to && from !== to && (from !== diff.value.from.id || to !== diff.value.to.id)) showDiff(to, from)
})
watch(() => props.deviceId, () => { diff.value = view.value = null; load() })

onMounted(async () => {
  await load()
  // Link aus der Benachrichtigung: ?config=<id> öffnet den Vergleich mit der Vorversion
  const id = route.query.config
  if (id && versions.value.some((v) => v.id === id) && versions.value.length > 1) showDiff(id)
})
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <section v-if="state && !hidden && (target || versions.length)" id="configs" class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="flex items-center gap-2 text-lg font-semibold"><FileCode2 class="h-5 w-5 text-blue-500" /> {{ $t('Konfiguration') }}</h2>
      <button v-if="target?.supported" class="btn-secondary" :disabled="busy || jobOpen" @click="fetchNow">
        <RefreshCw class="h-4 w-4" :class="(busy || jobOpen) && 'animate-spin'" /> {{ $t('Jetzt sichern') }}
      </button>
    </div>
    <p v-if="error" class="whitespace-pre-line text-sm text-red-400">{{ error }}</p>

    <div v-if="target" class="text-sm text-gray-400">
      <template v-if="jobOpen">{{ $t('Sicherung {p0} …', { p0: JOB[target.job.status] }) }}</template>
      <template v-else-if="target.backup_at">
        {{ $t('Letzte Sicherung {p0}:', { p0: formatDate(target.backup_at) }) }}
        <span :class="target.backup_status === 'ok' ? 'text-green-400' : 'text-red-400'">{{ target.backup_status === 'ok' ? $t('erfolgreich') : $t('fehlgeschlagen') }}</span>
        <span v-if="target.backup_error" class="text-red-400"> – {{ target.backup_error }}</span>
      </template>
      <template v-else>{{ $t('Noch nicht gesichert.') }}</template>
      <span v-if="!target.supported" class="text-amber-400"> {{ $t('Für dieses Geräteprofil ist keine Sicherung hinterlegt.') }}</span>
      <span v-else-if="target.backup && state.schedule"> {{ $t('· nachts um {schedule} Uhr', { schedule: state.schedule }) }}</span>
      <span v-else-if="!target.backup"> {{ $t('· nächtliche Sicherung aus') }}</span>
      <span v-if="target.inherited"> {{ $t('· über {name} (Stack)', { name: target.device.name }) }}</span>
    </div>

    <div v-if="versions.length" class="card overflow-x-auto p-0">
      <table class="w-full text-sm">
        <thead class="table-head">
          <tr><th class="px-4 py-2">{{ $t('Stand seit') }}</th><th class="px-4 py-2">{{ $t('Zuletzt bestätigt') }}</th><th class="px-4 py-2">{{ $t('Zeilen') }}</th><th class="px-4 py-2">{{ $t('Änderung') }}</th><th></th></tr>
        </thead>
        <tbody>
          <tr v-for="(v, i) in versions" :key="v.id" class="border-b border-gray-900">
            <td class="px-4 py-2">{{ formatDate(v.fetched_at) }}</td>
            <td class="px-4 py-2 text-gray-400">{{ formatDate(v.last_seen_at) }}</td>
            <td class="px-4 py-2 text-gray-400">{{ v.lines }}</td>
            <td class="px-4 py-2">
              <template v-if="v.added !== null"><span class="text-green-400">+{{ v.added }}</span> <span class="text-red-400">−{{ v.removed }}</span></template>
              <span v-else class="text-gray-500">{{ $t('erste Sicherung') }}</span>
            </td>
            <td class="whitespace-nowrap px-4 py-2 text-right">
              <button v-if="i < versions.length - 1" class="rounded p-1.5 text-gray-400 hover:text-blue-400" :title="$t('Mit Vorversion vergleichen')" :aria-label="$t('Mit Vorversion vergleichen')" @click="showDiff(v.id)"><GitCompare class="h-4 w-4" /></button>
              <button class="rounded p-1.5 text-gray-400 hover:text-blue-400" :title="$t('Anzeigen')" :aria-label="$t('Anzeigen')" @click="showConfig(v.id)"><FileCode2 class="h-4 w-4" /></button>
              <a class="inline-block rounded p-1.5 text-gray-400 hover:text-blue-400" :href="download(v.id, '?download=1')" :title="$t('Herunterladen')" :aria-label="$t('Herunterladen')"><Download class="h-4 w-4" /></a>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Vergleich -->
    <div v-if="diff" class="card space-y-3 p-0">
      <div class="flex flex-wrap items-center gap-2 border-b border-gray-800 px-4 py-2 text-sm">
        <select v-model="compare.from" class="input w-auto py-1 text-xs"><option v-for="v in versions" :key="v.id" :value="v.id">{{ label(v) }}</option></select>
        <span class="text-gray-500">→</span>
        <select v-model="compare.to" class="input w-auto py-1 text-xs"><option v-for="v in versions" :key="v.id" :value="v.id">{{ label(v) }}</option></select>
        <span class="ml-2"><span class="text-green-400">+{{ diff.added }}</span> <span class="text-red-400">−{{ diff.removed }}</span></span>
        <span class="flex-1" />
        <a class="btn-secondary py-1 text-xs" :href="download(diff.to.id, `/diff?format=unified&against=${diff.from.id}`)"><Download class="h-3.5 w-3.5" /> {{ $t('Diff') }}</a>
        <button class="rounded p-1.5 text-gray-400 hover:text-white" :title="$t('Schließen')" :aria-label="$t('Schließen')" @click="diff = null"><X class="h-4 w-4" /></button>
      </div>
      <p v-if="!diff.hunks.length" class="px-4 pb-3 text-sm text-gray-500">{{ $t('Keine Unterschiede.') }}</p>
      <div v-for="(hunk, h) in diff.hunks" :key="h" class="overflow-x-auto border-b border-gray-900 pb-1 last:border-0">
        <table class="w-full font-mono text-xs">
          <tbody>
            <tr v-for="(row, r) in hunk" :key="r" :class="ROW[row.type]">
              <td class="w-12 select-none px-2 text-right text-gray-600">{{ row.old ?? '' }}</td>
              <td class="w-12 select-none px-2 text-right text-gray-600">{{ row.new ?? '' }}</td>
              <td class="w-4 select-none text-center">{{ row.type }}</td>
              <td class="whitespace-pre pr-4">{{ row.text }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Einzelner Stand -->
    <div v-if="view" class="card p-0">
      <div class="flex items-center justify-between border-b border-gray-800 px-4 py-2 text-sm">
        <span>{{ $t('Stand seit {p0} · {lines} Zeilen', { p0: formatDate(view.fetched_at), lines: view.lines }) }}</span>
        <button class="rounded p-1.5 text-gray-400 hover:text-white" :title="$t('Schließen')" :aria-label="$t('Schließen')" @click="view = null"><X class="h-4 w-4" /></button>
      </div>
      <pre class="max-h-[32rem] overflow-auto px-4 py-3 text-xs text-gray-300">{{ view.content }}</pre>
    </div>
  </section>
</template>
