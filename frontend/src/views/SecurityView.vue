<script setup>
import { onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ChevronDown, ChevronRight, RefreshCw, Search, ShieldCheck, Undo2 } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { FINDING_STATUS, SEVERITY, formatDate, pageInfo } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'

const props = defineProps({ id: { type: String, required: true } })
const route = useRoute()
const router = useRouter()

const summary = ref(null)
const findings = ref([])
const info = ref(null)
const error = ref('')
const busy = ref(false)
const accepting = ref(null) // { finding, reason, until }
const showRules = ref(false)
const expanded = ref(new Set())
const nvd = (id) => `https://nvd.nist.gov/vuln/detail/${encodeURIComponent(id)}`
function toggle(f) {
  const next = new Set(expanded.value)
  next.has(f.id) ? next.delete(f.id) : next.add(f.id)
  expanded.value = next
}

const filter = reactive({
  status: route.query.status || 'open',
  severity: route.query.severity || '',
  rule: route.query.rule || '',
  search: route.query.search || '',
  page: Number(route.query.page) || 1,
})

async function loadSummary() {
  summary.value = (await api.get(`/api/v1/customers/${props.id}/security`)).data.data
}

async function load() {
  error.value = ''
  const query = { status: filter.status !== 'open' ? filter.status : undefined, severity: filter.severity || undefined, rule: filter.rule || undefined, search: filter.search || undefined, page: filter.page > 1 ? filter.page : undefined }
  router.replace({ query })
  try {
    const { data } = await api.get(`/api/v1/customers/${props.id}/security/findings`, { params: { ...query, status: filter.status } })
    findings.value = data.data
    info.value = pageInfo(data)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

let timer
watch(() => [filter.status, filter.severity, filter.rule], () => { filter.page = 1; load() })
watch(() => filter.search, () => { clearTimeout(timer); timer = setTimeout(() => { filter.page = 1; load() }, 250) })

async function runChecks() {
  busy.value = true
  error.value = ''
  try {
    await api.post(`/api/v1/customers/${props.id}/security/check`)
    await Promise.all([loadSummary(), load()])
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function accept() {
  const a = accepting.value
  try {
    await api.post(`/api/v1/security/findings/${a.finding.id}/accept`, { reason: a.reason, until: a.until || null })
    accepting.value = null
    await Promise.all([loadSummary(), load()])
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function reopen(f) {
  try {
    await api.post(`/api/v1/security/findings/${f.id}/reopen`)
    await Promise.all([loadSummary(), load()])
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function toggleRule(rule) {
  try {
    await api.patch(`/api/v1/customers/${props.id}/security/rules/${rule.key}`, { enabled: !rule.enabled })
    await Promise.all([loadSummary(), load()])
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function subjectLink(f) {
  if (f.link?.type === 'device' && f.link.id) return { name: 'device', params: { id: f.link.id }, query: f.link.port ? { port: f.link.port } : {} }
  if (f.link?.type === 'networks') return { name: 'customer-networks', params: { id: props.id } }
  if (f.link?.type === 'scans') return { name: 'customer-scans', params: { id: props.id }, query: { host: f.host } }
  return null
}

function inDays(days) {
  const d = new Date()
  d.setDate(d.getDate() + days)
  return d.toISOString().slice(0, 10)
}

onMounted(async () => {
  try {
    await loadSummary()
  } catch (e) {
    error.value = errorMessage(e)
  }
  load()
})
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-4">
      <ErrorBox :message="error" />

      <div v-if="summary" class="flex flex-wrap items-stretch gap-2">
        <button
          v-for="(s, key) in SEVERITY"
          :key="key"
          class="card min-w-24 flex-1 px-3 py-2 text-left transition hover:border-gray-600"
          :class="filter.severity === key && filter.status === 'open' && 'border-blue-500'"
          @click="Object.assign(filter, { status: 'open', severity: filter.severity === key ? '' : key })"
        >
          <div class="text-2xl font-semibold" :class="summary.open[key] ? '' : 'text-gray-600'">{{ summary.open[key] }}</div>
          <span class="rounded px-1.5 py-0.5 text-xs" :class="s.class">{{ s.label }}</span>
        </button>
        <div class="card flex min-w-60 flex-col justify-between gap-2 px-3 py-2 text-sm">
          <div class="text-gray-400">
            {{ $t('Letzte Prüfung: {p0}', { p0: summary.last_run ? formatDate(summary.last_run.started_at) : $t('noch nie') }) }}
            <span v-if="summary.accepted" class="block text-xs">{{ $t('{accepted} akzeptiert', { accepted: summary.accepted }) }}</span>
            <span v-if="summary.last_run?.error" class="block text-xs text-red-400" :title="summary.last_run.error">{{ $t('Regelfehler beim letzten Lauf') }}</span>
          </div>
          <button v-if="summary.can_manage" class="btn-secondary justify-center" :disabled="busy" @click="runChecks">
            <RefreshCw class="h-4 w-4" :class="busy && 'animate-spin'" /> {{ $t('Jetzt prüfen') }}
          </button>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <div class="relative min-w-48 flex-1">
          <Search class="absolute left-3 top-2.5 h-4 w-4 text-gray-500" />
          <input v-model="filter.search" class="input pl-9" :placeholder="$t('Titel, Gerät, SSID, IP')" />
        </div>
        <select v-model="filter.status" class="input w-auto">
          <option v-for="(t, k) in FINDING_STATUS" :key="k" :value="k">{{ t }}</option>
          <option value="all">{{ $t('Alle') }}</option>
        </select>
        <select v-model="filter.rule" class="input w-auto max-w-64">
          <option value="">{{ $t('Alle Regeln') }}</option>
          <option v-for="r in summary?.rules" :key="r.key" :value="r.key">{{ r.name }}</option>
        </select>
        <button class="btn-secondary" @click="showRules = !showRules">{{ $t('Regeln') }}</button>
      </div>

      <div v-if="showRules && summary" class="card divide-y divide-gray-800 p-0">
        <div v-for="r in summary.rules" :key="r.key" class="flex items-start justify-between gap-4 px-4 py-3" :class="!r.enabled && 'opacity-60'">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <span class="font-medium">{{ r.name }}</span>
              <span class="rounded px-1.5 py-0.5 text-xs" :class="SEVERITY[r.severity]?.class">{{ SEVERITY[r.severity]?.label }}</span>
              <code class="text-xs text-gray-500">{{ r.key }} v{{ r.version }}</code>
              <span v-if="r.open" class="text-xs text-gray-400">{{ $t('{open} offen', { open: r.open }) }}</span>
            </div>
            <p class="mt-1 text-sm text-gray-400">{{ r.description }}</p>
          </div>
          <label v-if="summary.can_manage" class="flex shrink-0 items-center gap-2 text-sm text-gray-300">
            <input type="checkbox" :checked="r.enabled" @change="toggleRule(r)" /> {{ $t('aktiv') }}
          </label>
          <span v-else class="shrink-0 text-sm text-gray-500">{{ r.enabled ? $t('aktiv') : $t('aus') }}</span>
        </div>
      </div>

      <form v-if="accepting" class="card space-y-3" @submit.prevent="accept">
        <div class="font-medium">{{ $t('Befund akzeptieren: {title}', { title: accepting.finding.title }) }}</div>
        <p class="text-sm text-gray-400">{{ $t('Das Risiko wird bewusst getragen. Begründung und Ablaufdatum stehen im Journal; nach Ablauf öffnet die nächste Prüfung den Befund wieder.') }}</p>
        <textarea v-model="accepting.reason" class="input" rows="2" :placeholder="$t('Begründung, z. B. „Gast-Hotspot mit Captive Portal, mit Kunde abgestimmt“')" required />
        <div class="flex flex-wrap items-center gap-2 text-sm">
          <label class="text-gray-400">{{ $t('gültig bis') }}</label>
          <input v-model="accepting.until" type="date" class="input w-auto" :min="inDays(1)" />
          <button v-for="d in [30, 90, 365]" :key="d" type="button" class="btn-secondary px-2 py-1 text-xs" @click="accepting.until = inDays(d)">{{ $t('{d} Tage', { d }) }}</button>
          <button type="button" class="btn-secondary px-2 py-1 text-xs" @click="accepting.until = ''">{{ $t('unbefristet') }}</button>
        </div>
        <div class="flex justify-end gap-2">
          <button type="button" class="btn-secondary" @click="accepting = null">{{ $t('Abbrechen') }}</button>
          <button class="btn-primary">{{ $t('Akzeptieren') }}</button>
        </div>
      </form>

      <div class="card overflow-x-auto p-0">
        <table class="w-full text-sm">
          <thead class="table-head">
            <tr><th class="px-4 py-2">{{ $t('Schwere') }}</th><th class="px-4 py-2">{{ $t('Befund') }}</th><th class="px-4 py-2">{{ $t('Betrifft') }}</th><th class="px-4 py-2">{{ $t('Gesehen') }}</th><th /></tr>
          </thead>
          <tbody class="divide-y divide-gray-800">
            <tr v-for="f in findings" :key="f.id" class="align-top">
              <td class="px-4 py-2"><span class="whitespace-nowrap rounded px-1.5 py-0.5 text-xs" :class="SEVERITY[f.severity]?.class">{{ SEVERITY[f.severity]?.label }}</span></td>
              <td class="px-4 py-2">
                <div class="font-medium">{{ f.title }}</div>
                <div v-if="f.details" class="text-xs text-gray-400">{{ f.details }}</div>
                <div class="mt-0.5 flex flex-wrap items-center gap-x-2 text-xs text-gray-500">
                  {{ f.rule_name }}
                  <a v-if="f.cve" :href="nvd(f.cve)" target="_blank" rel="noopener noreferrer" class="font-mono text-blue-400 hover:underline">{{ f.cve }}</a>
                  <button v-if="f.data?.cves?.length > 1" class="flex items-center text-blue-400 hover:underline" @click="toggle(f)">
                    <component :is="expanded.has(f.id) ? ChevronDown : ChevronRight" class="h-3 w-3" /> {{ $t('alle {total} CVEs', { total: f.data.total }) }}
                  </button>
                </div>
                <table v-if="expanded.has(f.id)" class="mt-2 w-full text-xs">
                  <tr v-for="c in f.data.cves" :key="c.id" class="border-t border-gray-800 align-top">
                    <td class="whitespace-nowrap py-1 pr-2"><a :href="nvd(c.id)" target="_blank" rel="noopener noreferrer" class="font-mono text-blue-400 hover:underline">{{ c.id }}</a></td>
                    <td class="whitespace-nowrap py-1 pr-2"><span class="rounded px-1" :class="SEVERITY[c.severity]?.class">{{ c.score ?? '–' }}</span></td>
                    <td class="py-1 pr-2 text-gray-400"><span v-if="c.kev" class="mr-1 rounded bg-red-900/70 px-1 text-red-200" :title="$t('CISA: Known Exploited Vulnerabilities')">{{ $t('aktiv ausgenutzt') }}</span>{{ c.summary }}</td>
                    <td class="whitespace-nowrap py-1 text-gray-500">{{ c.published }}</td>
                  </tr>
                  <tr v-if="f.data.total > f.data.cves.length"><td colspan="4" class="py-1 text-gray-500">{{ $t('… und {p0} weitere', { p0: f.data.total - f.data.cves.length }) }}</td></tr>
                </table>
                <div v-if="f.status === 'accepted'" class="mt-1 text-xs text-sky-300">
                  {{ $t('Akzeptiert von {p0}{p1}: {accepted_reason}', { p0: f.accepted_by || '–', p1: f.accepted_until ? $t(' bis {date}', { date: formatDate(f.accepted_until, false) }) : $t(' (unbefristet)'), accepted_reason: f.accepted_reason }) }}
                </div>
                <div v-if="f.status === 'fixed'" class="mt-1 text-xs text-green-400">{{ $t('Behoben {p0}', { p0: formatDate(f.fixed_at) }) }}</div>
              </td>
              <td class="px-4 py-2 text-gray-400">
                <RouterLink v-if="subjectLink(f)" :to="subjectLink(f)" class="hover:text-blue-400">{{ f.subject_label || $t('öffnen') }}</RouterLink>
                <span v-else>{{ f.subject_label || '–' }}</span>
                <div v-if="f.host" class="font-mono text-xs">{{ f.host }}<span v-if="f.service" class="ml-1 text-gray-500">{{ f.service }}</span></div>
              </td>
              <td class="whitespace-nowrap px-4 py-2 text-xs text-gray-400">
                {{ $t('seit {p0}', { p0: formatDate(f.first_seen_at, false) }) }}<br />{{ $t('zuletzt {p0}', { p0: formatDate(f.last_seen_at) }) }}
              </td>
              <td class="whitespace-nowrap px-2 py-2 text-right">
                <template v-if="summary?.can_manage">
                  <button v-if="f.status === 'open'" class="btn-secondary px-2 py-1 text-xs" :title="$t('Risiko bewusst tragen')" @click="accepting = { finding: f, reason: '', until: inDays(90) }">
                    <ShieldCheck class="h-3.5 w-3.5" /> {{ $t('Akzeptieren') }}
                  </button>
                  <button v-else-if="f.status === 'accepted'" class="btn-secondary px-2 py-1 text-xs" @click="reopen(f)"><Undo2 class="h-3.5 w-3.5" /> {{ $t('Zurücknehmen') }}</button>
                </template>
              </td>
            </tr>
            <tr v-if="!findings.length">
              <td colspan="5" class="px-4 py-3 text-gray-500">{{ filter.status === 'open' && !filter.severity && !filter.rule && !filter.search ? $t('Keine offenen Befunde.') : $t('Keine Befunde für diesen Filter.') }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <Pager :info="info" @page="(p) => { filter.page = p; load() }" />
    </div>
  </div>
</template>
