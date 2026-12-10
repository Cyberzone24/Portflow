<script setup>
// Statistik je Kunde (#20): Kennzahlen mit Verlauf, Portauslastung je Switch, Bestand und Befunde
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { Table2 } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { SEVERITY, formatDate } from '../utils/network'
import { formatDay, formatNumber, percent } from '../utils/stats'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Sparkline from '../components/Sparkline.vue'
import TrendChart from '../components/TrendChart.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const RANGES = [30, 90, 365]
const days = ref(90)
const stats = ref(null)
const history = ref([])
const series = ref({})
const metric = ref('ports_active')
const showTable = ref(false)
const loading = ref(false)
const error = ref('')

async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await api.get(`/api/v1/customers/${props.id}/stats`, { params: { days: days.value } })
    stats.value = data.data
    history.value = data.history
    series.value = data.series
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch(days, load)

const values = (key) => history.value.map((h) => h.metrics?.[key] ?? null)
// Veränderung seit dem ersten Tag im Zeitraum
function delta(key) {
  const v = values(key).filter((n) => n !== null)
  return v.length > 1 ? v.at(-1) - v[0] : null
}
const since = computed(() => history.value[0] && formatDay(history.value[0].day))

const tiles = computed(() => {
  const s = stats.value
  if (!s) return []
  const to = (name, query) => ({ name, params: { id: props.id }, query })
  return [
    { key: 'devices', label: t('Geräte'), value: formatNumber(s.devices.total), note: s.devices.without_location ? t('{n} ohne Ort', { n: s.devices.without_location }) : t('alle mit Ort'), to: to('customer-devices') },
    { key: 'ports_active', unit: t('aktive Ports'), label: t('Portauslastung'), value: percent(s.ports.utilization), note: s.ports.observed ? t('{active} von {observed} beobachteten Ports aktiv', { active: formatNumber(s.ports.active), observed: formatNumber(s.ports.observed) }) : t('{documented} von {total} Ports verkabelt (keine Ist-Daten)', { documented: formatNumber(s.ports.documented), total: formatNumber(s.ports.total) }) },
    { key: null, label: t('Freie Ports'), value: formatNumber(s.ports.free), note: t('ohne Link und ohne Kabel'), to: to('customer-reports', { r: 'stale' }) },
    { key: 'chain_complete', unit: t('Ketten'), label: t('Vollständige Ketten'), value: s.chain.total ? percent((100 * s.chain.complete) / s.chain.total) : '–', note: t('{p0} von {p1} in der Portview', { p0: formatNumber(s.chain.complete), p1: formatNumber(s.chain.total) }), to: to('customer-portview') },
    { key: 'drift', label: t('Abweichungen'), value: formatNumber(s.drift.total), note: t('Soll ≠ Ist'), to: to('customer-drift') },
    { key: 'findings_open', label: t('Offene Befunde'), value: formatNumber(s.findings.open), note: t('{p0} hoch oder kritisch', { p0: formatNumber(s.series.findings_high) }), to: to('customer-security') },
    { key: 'clients_24h', label: t('Clients (24 h)'), value: formatNumber(s.clients.last_24h), note: t('{p0} in 7 Tagen', { p0: formatNumber(s.clients.last_7d) }), to: to('customer-reports', { r: 'clients' }) },
  ]
})

const trend = computed(() => history.value.map((h) => ({ day: h.day, value: h.metrics?.[metric.value] ?? null })).filter((p) => p.value !== null))

const switches = computed(() => stats.value?.ports.per_device ?? [])
const meter = (d) => (d.observed ? { part: d.active, of: d.observed, basis: t('aktiv') } : { part: d.documented, of: d.total, basis: t('verkabelt') })

const maxType = computed(() => Math.max(1, ...(stats.value?.devices.by_type ?? []).map((t) => t.count)))
const severities = computed(() => Object.entries(stats.value?.findings.by_severity ?? {}).map(([key, count]) => ({ key, count })))
const maxSeverity = computed(() => Math.max(1, ...severities.value.map((s) => s.count)))
</script>

<template>
  <div class="space-y-6">
    <CustomerTabs :customer-id="id" />

    <!-- Zeitraum gilt für alle Verläufe auf der Seite -->
    <div class="flex flex-wrap items-center gap-2">
      <div class="inline-flex rounded-lg border border-gray-800 bg-gray-900 p-0.5" role="group" :aria-label="$t('Zeitraum')">
        <button
          v-for="r in RANGES"
          :key="r"
          class="rounded-md px-3 py-1.5 text-sm"
          :class="days === r ? 'bg-gray-800 text-white' : 'text-gray-400 hover:text-white'"
          :aria-pressed="days === r"
          @click="days = r"
        >{{ r === 365 ? $t('1 Jahr') : $t('{n} Tage', { n: r }) }}</button>
      </div>
      <span v-if="stats" class="text-xs text-gray-500">{{ $t('Stand {p0}', { p0: formatDate(stats.generated_at) }) }}<template v-if="since"> {{ $t('· Verlauf ab {since}', { since }) }}</template></span>
    </div>

    <ErrorBox :message="error" />

    <div v-if="stats" class="space-y-6 transition-opacity" :class="loading && 'opacity-60'">
      <!-- Kennzahlen -->
      <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <component
          :is="t.to ? RouterLink : 'div'"
          v-for="t in tiles"
          :key="t.label"
          :to="t.to"
          class="card flex flex-col gap-1"
          :class="t.to && 'hover:border-gray-700'"
        >
          <div class="text-sm text-gray-400">{{ t.label }}</div>
          <div class="flex items-end justify-between gap-2">
            <div class="text-2xl font-semibold text-white">{{ t.value }}</div>
            <Sparkline v-if="t.key" :values="values(t.key)" />
          </div>
          <div class="text-xs text-gray-500">
            {{ t.note }}
            <template v-if="t.key && delta(t.key) !== null"> · {{ delta(t.key) > 0 ? '+' : '' }}{{ formatNumber(delta(t.key)) }}<template v-if="t.unit"> {{ t.unit }}</template> {{ $t('seit {since}', { since }) }}</template>
          </div>
        </component>
      </div>

      <!-- Verlauf -->
      <section class="card space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h2 class="font-semibold text-white">{{ $t('Verlauf: {p0}', { p0: series[metric] }) }}</h2>
          <div class="flex items-center gap-2">
            <select v-model="metric" class="input w-auto" :aria-label="$t('Kennzahl')">
              <option v-for="(text, key) in series" :key="key" :value="key">{{ text }}</option>
            </select>
            <button class="btn-secondary" :aria-pressed="showTable" :title="$t('Als Tabelle')" :aria-label="$t('Als Tabelle')" @click="showTable = !showTable"><Table2 class="h-4 w-4" /></button>
          </div>
        </div>
        <TrendChart v-if="!showTable" :points="trend" :label="series[metric]" />
        <div v-else class="max-h-72 overflow-y-auto">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="py-2">{{ $t('Tag') }}</th><th class="py-2 text-right">{{ series[metric] }}</th></tr></thead>
            <tbody>
              <tr v-for="p in [...trend].reverse()" :key="p.day" class="border-b border-gray-900">
                <td class="py-1.5 text-gray-300">{{ formatDay(p.day, true) }}</td>
                <td class="py-1.5 text-right tabular-nums text-white">{{ formatNumber(p.value) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="trend.length < 2" class="text-xs text-gray-500">{{ $t('Der Verlauf füllt sich mit jedem Tag: Portflow speichert die Kennzahlen jede Nacht.') }}</p>
      </section>

      <div class="grid gap-6 lg:grid-cols-2">
        <!-- Portauslastung je Switch -->
        <section class="card space-y-3 lg:col-span-2">
          <div>
            <h2 class="font-semibold text-white">{{ $t('Portauslastung je Gerät') }}</h2>
            <p class="text-xs text-gray-500">{{ $t('Aktive von beobachteten Netzwerkports; ohne Ist-Daten verkabelte von allen Ports.') }}</p>
          </div>
          <p v-if="!switches.length" class="text-sm text-gray-500">{{ $t('Keine Switches, Router oder Access Points dokumentiert.') }}</p>
          <ul class="divide-y divide-gray-900">
            <li v-for="d in switches" :key="d.id" class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 py-2 md:grid-cols-[14rem_minmax(0,1fr)_7rem]">
              <div class="min-w-0">
                <RouterLink :to="{ name: 'device', params: { id: d.id } }" class="block truncate text-sm text-gray-200 hover:text-blue-400">{{ d.name }}</RouterLink>
                <div class="truncate text-xs text-gray-500">{{ d.location || $t('ohne Ort') }}</div>
              </div>
              <div
                class="order-last col-span-2 h-2 rounded-full bg-blue-500/15 md:order-none md:col-span-1"
                role="meter"
                :aria-valuenow="meter(d).part"
                aria-valuemin="0"
                :aria-valuemax="meter(d).of"
                :aria-label="$t('{name}: {part} von {of} Ports {basis}', { name: d.name, part: meter(d).part, of: meter(d).of, basis: meter(d).basis })"
                :title="$t('{part} von {of} Ports {basis} · {documented} verkabelt · {free} frei', { part: meter(d).part, of: meter(d).of, basis: meter(d).basis, documented: d.documented, free: d.free })"
              >
                <div class="h-2 rounded-full bg-blue-500" :style="{ width: `${meter(d).of ? (100 * meter(d).part) / meter(d).of : 0}%` }" />
              </div>
              <div class="text-right text-sm tabular-nums text-gray-200">
                {{ percent(d.utilization) }}
                <div class="text-xs text-gray-500">{{ meter(d).part }}/{{ meter(d).of }} {{ meter(d).basis }}</div>
              </div>
            </li>
          </ul>
        </section>

        <!-- Geräte je Typ -->
        <section class="card space-y-3">
          <h2 class="font-semibold text-white">{{ $t('Geräte je Typ') }}</h2>
          <ul class="space-y-2">
            <li v-for="t in stats.devices.by_type" :key="t.type" class="grid grid-cols-[8rem_minmax(0,1fr)] items-center gap-3 text-sm">
              <RouterLink :to="{ name: 'customer-devices', params: { id }, query: { type: t.type } }" class="truncate text-gray-300 hover:text-blue-400">{{ t.label }}</RouterLink>
              <div class="flex items-center gap-2">
                <div class="h-3 rounded-r bg-blue-500" :style="{ width: `${(85 * t.count) / maxType}%` }" :title="`${t.label}: ${t.count}`" />
                <span class="tabular-nums text-gray-200">{{ formatNumber(t.count) }}</span>
              </div>
            </li>
          </ul>
        </section>

        <!-- Offene Befunde -->
        <section class="card space-y-3">
          <div class="flex items-baseline justify-between">
            <h2 class="font-semibold text-white">{{ $t('Offene Befunde nach Schwere') }}</h2>
            <RouterLink :to="{ name: 'customer-security', params: { id } }" class="text-xs text-blue-400 hover:underline">{{ $t('Zur Sicherheit') }}</RouterLink>
          </div>
          <ul class="space-y-2">
            <li v-for="s in severities" :key="s.key" class="grid grid-cols-[8rem_minmax(0,1fr)] items-center gap-3 text-sm">
              <span class="text-gray-300">{{ SEVERITY[s.key]?.label ?? s.key }}</span>
              <div class="flex items-center gap-2">
                <div v-if="s.count" class="h-3 rounded-r bg-blue-500" :style="{ width: `${(85 * s.count) / maxSeverity}%` }" :title="`${s.count}`" />
                <span class="tabular-nums" :class="s.count ? 'text-gray-200' : 'text-gray-600'">{{ formatNumber(s.count) }}</span>
              </div>
            </li>
          </ul>
          <p class="text-xs text-gray-500">
            {{ $t('Aus Konfigurationsprüfung {p0}, aus Scans {p1}', { p0: formatNumber(stats.findings.by_source.check ?? 0), p1: formatNumber(stats.findings.by_source.scan ?? 0) }) }}
          </p>
        </section>
      </div>
    </div>
    <p v-else-if="loading" class="text-sm text-gray-500">{{ $t('Lade Kennzahlen …') }}</p>
  </div>
</template>
