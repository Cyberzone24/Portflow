<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { Ban, Bug, Copy, KeyRound, Play, Plus, Radar, Search, Trash2 } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { SEVERITY, formatDate, pageInfo } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const route = useRoute()

const sensors = ref([])
const localSensor = ref(null)
const jobs = ref([])
const jobsInfo = ref(null)
const allowed = ref({ discovery: true, vulnerability: false })
const anyAllowed = computed(() => Object.values(allowed.value).some(Boolean))
const ranges = ref([])
const sites = ref([])
const hosts = ref([])
const hostsInfo = ref(null)
const policies = ref([])
const canManage = ref(false)
const error = ref('')
const notice = ref('')

const sensorForm = ref(null)
const enrollment = ref(null) // { sensor, token }
const scan = reactive({ type: 'discovery', ip_range_ids: [], targets: '', exclude: '', sensor_id: '' })
const policyForm = ref(null)
const openJob = ref(null)
const hostFilter = reactive({ search: route.query.host || '', unknown: false, page: 1 })
const jobsPage = ref(1)

const STATE = {
  online: ['online', 'bg-green-900/60 text-green-300'],
  offline: ['offline', 'bg-red-900/60 text-red-300'],
  pending: [t('wartet auf Enrollment'), 'bg-amber-900/60 text-amber-200'],
  revoked: [t('gesperrt'), 'bg-gray-800 text-gray-400'],
}
const JOB_STATUS = { queued: t('wartet'), running: t('läuft'), done: t('fertig'), failed: t('fehlgeschlagen'), cancelled: t('abgebrochen'), expired: t('verfallen') }
const TYPE = {
  discovery: { label: t('Discovery'), hint: t('Ping- und Port-Scan (Top-Ports, schnelle Diensterkennung).'), contract: t('Netzwerk-Scan (network_scan)') },
  vulnerability: { label: t('Schwachstellen'), hint: t('Top 1000 Ports mit gründlicher Versionserkennung; Portflow gleicht die Versionen mit der NVD ab (CVE). Kann der Sensor Nuclei, prüft er zusätzlich die Web-Dienste mit nicht-invasiven Templates. Dauert deutlich länger, höchstens 1024 Adressen.'), contract: t('Schwachstellen-Scan (vulnerability_scan)') },
}
const JOB_CLASS = { queued: 'text-amber-300', running: 'text-blue-300', done: 'text-green-400', failed: 'text-red-400', cancelled: 'text-gray-500', expired: 'text-gray-500' }

const usableSensors = computed(() => sensors.value.filter((s) => s.state !== 'revoked' && s.state !== 'pending'))
const hasOpenJobs = computed(() => jobs.value.some((j) => ['queued', 'running'].includes(j.status)))
const dockerCommand = computed(() => enrollment.value
  ? [
      'docker run -d --name portflow-sensor --restart unless-stopped --network host \\',
      `  -e PORTFLOW_URL=${window.location.origin} \\`,
      `  -e PORTFLOW_ENROLLMENT_TOKEN=${enrollment.value.token} \\`,
      '  -v portflow-sensor:/var/lib/portflow-sensor \\',
      '  ghcr.io/cyberzone24/portflow-sensor:edge',
    ].join('\n')
  : '')

async function loadSensors() {
  const { data } = await api.get(`/api/v1/customers/${props.id}/sensors`)
  sensors.value = data.data
  localSensor.value = data.local
}
async function loadJobs() {
  const { data } = await api.get(`/api/v1/customers/${props.id}/scans`, { params: { page: jobsPage.value } })
  jobs.value = data.data
  jobsInfo.value = pageInfo(data)
  allowed.value = data.allowed
  if (!allowed.value[scan.type]) scan.type = Object.keys(allowed.value).find((t) => allowed.value[t]) || 'discovery'
}
async function loadHosts() {
  const { data } = await api.get(`/api/v1/customers/${props.id}/scan-hosts`, { params: { search: hostFilter.search || undefined, unknown: hostFilter.unknown ? 1 : undefined, page: hostFilter.page, per_page: 50 } })
  hosts.value = data.data
  hostsInfo.value = pageInfo(data)
}
async function loadAll() {
  error.value = ''
  try {
    const [r, c, p, s] = await Promise.all([
      api.get(`/api/v1/customers/${props.id}/ip-ranges`),
      api.get(`/api/v1/customers/${props.id}`),
      api.get(`/api/v1/customers/${props.id}/scan-policies`),
      api.get(`/api/v1/customers/${props.id}/security`),
    ])
    ranges.value = r.data.data
    sites.value = c.data.data.sites || []
    policies.value = p.data.data
    canManage.value = s.data.data.can_manage
    await Promise.all([loadSensors(), loadJobs(), loadHosts()])
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function call(fn, message = '') {
  error.value = ''
  notice.value = ''
  try {
    await fn()
    if (message) notice.value = message
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function saveSensor() {
  return call(async () => {
    const { data } = await api.post(`/api/v1/customers/${props.id}/sensors`, { name: sensorForm.value.name, site_id: sensorForm.value.site_id || null })
    enrollment.value = { sensor: data.data, token: data.data.enrollment_token }
    sensorForm.value = null
    await loadSensors()
  })
}
function newEnrollment(s) {
  if (!confirm(t('Neues Enrollment-Token für „{name}“ erzeugen? Das bisherige Sensor-Token bleibt gültig, bis der Sensor neu eingeschrieben ist.', { name: s.name }))) return
  return call(async () => {
    const { data } = await api.post(`/api/v1/sensors/${s.id}/enrollment`)
    enrollment.value = { sensor: data.data, token: data.data.enrollment_token }
    await loadSensors()
  })
}
function revoke(s) {
  if (!confirm(t('Sensor „{name}“ sofort sperren? Offene Aufträge werden abgebrochen.', { name: s.name }))) return
  return call(async () => { await api.post(`/api/v1/sensors/${s.id}/revoke`); await Promise.all([loadSensors(), loadJobs()]) }, t('Sensor gesperrt.'))
}
function removeSensor(s) {
  if (!confirm(t('Sensor „{name}“ löschen?', { name: s.name }))) return
  return call(async () => { await api.delete(`/api/v1/sensors/${s.id}`); await loadSensors() })
}
function copy(text) {
  navigator.clipboard?.writeText(text)
  notice.value = t('In die Zwischenablage kopiert.')
}

const lines = (text) => text.split(/[\s,;]+/).map((t) => t.trim()).filter(Boolean)
function startScan() {
  return call(async () => {
    await api.post(`/api/v1/customers/${props.id}/scans`, {
      type: scan.type,
      ip_range_ids: scan.ip_range_ids.length ? scan.ip_range_ids : undefined,
      targets: lines(scan.targets).length ? lines(scan.targets) : undefined,
      exclude: lines(scan.exclude),
      sensor_id: scan.sensor_id || undefined,
    })
    Object.assign(scan, { ip_range_ids: [], targets: '', exclude: '' })
    jobsPage.value = 1
    await loadJobs()
  }, t('Scan beauftragt. Der Sensor holt ihn beim nächsten Abruf ab.'))
}
function cancelJob(j) {
  return call(async () => { await api.post(`/api/v1/scans/${j.id}/cancel`); await loadJobs() })
}
async function toggleJob(j) {
  if (openJob.value?.id === j.id) {
    openJob.value = null
    return
  }
  await call(async () => { openJob.value = (await api.get(`/api/v1/scans/${j.id}`)).data.data })
}

function editPolicy(siteId = null) {
  const p = policies.value.find((x) => x.site_id === siteId) || {}
  policyForm.value = { site_id: siteId, exclusions: (p.exclusions || []).join('\n'), window_start: p.window_start || '', window_end: p.window_end || '', max_rate: p.max_rate || null, top_ports: p.top_ports || null }
}
watch(() => policyForm.value?.site_id, (siteId, old) => { if (policyForm.value && siteId !== old && old !== undefined) editPolicy(siteId) })
function savePolicy() {
  const f = policyForm.value
  return call(async () => {
    await api.put(`/api/v1/customers/${props.id}/scan-policies`, {
      site_id: f.site_id || null, exclusions: lines(f.exclusions), window_start: f.window_start || null, window_end: f.window_end || null,
      max_rate: f.max_rate || null, top_ports: f.top_ports || null,
    })
    policies.value = (await api.get(`/api/v1/customers/${props.id}/scan-policies`)).data.data
    policyForm.value = null
  }, t('Scan-Richtlinie gespeichert.'))
}
const siteName = (id) => (id ? sites.value.find((s) => s.id === id)?.name || '?' : t('alle Standorte'))

let hostTimer
watch(() => hostFilter.search, () => { clearTimeout(hostTimer); hostTimer = setTimeout(() => { hostFilter.page = 1; loadHosts() }, 250) })
watch(() => hostFilter.unknown, () => { hostFilter.page = 1; loadHosts() })

// Offene Aufträge: alle 5 s aktualisieren
let poll
onMounted(() => {
  loadAll()
  poll = setInterval(async () => {
    if (!hasOpenJobs.value) return
    try {
      await loadJobs()
      if (!hasOpenJobs.value) await Promise.all([loadHosts(), loadSensors()])
    } catch { /* nächster Versuch */ }
  }, 5000)
})
onUnmounted(() => clearInterval(poll))
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-6">
      <ErrorBox :message="error" />
      <p v-if="notice" class="rounded-lg border border-green-900 bg-green-950/40 px-3 py-2 text-sm text-green-300">{{ notice }}</p>

      <!-- Sensoren -->
      <section class="space-y-2">
        <div class="flex items-center justify-between">
          <h2 class="text-lg font-medium">{{ $t('Sensoren') }}</h2>
          <button v-if="canManage" class="btn-secondary" @click="sensorForm = { name: '', site_id: sites.length === 1 ? sites[0].id : '' }"><Plus class="h-4 w-4" /> {{ $t('Sensor einrichten') }}</button>
        </div>
        <p class="text-sm text-gray-400">{{ $t('Der Sensor läuft beim Kunden (Docker, VM, Raspberry Pi) und baut nur ausgehende HTTPS-Verbindungen zu Portflow auf. Er scannt ausschließlich dokumentierte IP-Bereiche dieses Kunden.') }}</p>

        <form v-if="sensorForm" class="card flex flex-wrap items-end gap-3" @submit.prevent="saveSensor">
          <div class="min-w-48 flex-1"><label class="label">{{ $t('Name') }}</label><input v-model="sensorForm.name" class="input" :placeholder="$t('z. B. Sensor Zentrale')" required /></div>
          <div class="min-w-48">
            <label class="label">{{ $t('Standort') }}</label>
            <select v-model="sensorForm.site_id" class="input"><option value="">{{ $t('– alle Standorte –') }}</option><option v-for="s in sites" :key="s.id" :value="s.id">{{ s.name }}</option></select>
          </div>
          <button type="button" class="btn-secondary" @click="sensorForm = null">{{ $t('Abbrechen') }}</button>
          <button class="btn-primary">{{ $t('Anlegen') }}</button>
        </form>

        <div v-if="enrollment" class="card space-y-2 border-amber-700">
          <div class="flex items-center gap-2 font-medium"><KeyRound class="h-4 w-4 text-amber-400" /> {{ $t('Enrollment für „{name}“', { name: enrollment.sensor.name }) }}</div>
          <p class="text-sm text-gray-400">{{ $t('Das Token ist 24 Stunden gültig, nur einmal nutzbar und wird nur jetzt angezeigt. Danach erhält der Sensor ein eigenes, sperrbares Token.') }}</p>
          <div class="flex items-center gap-2">
            <code class="flex-1 break-all rounded bg-gray-950 px-2 py-1 text-sm">{{ enrollment.token }}</code>
            <button class="btn-secondary px-2" :title="$t('Kopieren')" :aria-label="$t('Kopieren')" @click="copy(enrollment.token)"><Copy class="h-4 w-4" /></button>
          </div>
          <pre class="overflow-x-auto rounded bg-gray-950 p-2 text-xs text-gray-300">{{ dockerCommand }}</pre>
          <div class="flex justify-end gap-2">
            <button class="btn-secondary" @click="copy(dockerCommand)"><Copy class="h-4 w-4" /> {{ $t('Befehl kopieren') }}</button>
            <button class="btn-secondary" @click="enrollment = null; loadSensors()">{{ $t('Fertig') }}</button>
          </div>
        </div>

        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Sensor') }}</th><th class="px-4 py-2">{{ $t('Status') }}</th><th class="px-4 py-2">{{ $t('Standort') }}</th><th class="px-4 py-2">{{ $t('Version / Host') }}</th><th class="px-4 py-2">{{ $t('Zuletzt gesehen') }}</th><th /></tr></thead>
            <tbody class="divide-y divide-gray-800">
              <tr v-for="s in sensors" :key="s.id">
                <td class="px-4 py-2 font-medium">{{ s.name }}<div v-if="s.token_hint" class="font-mono text-xs font-normal text-gray-500">{{ $t('Token …{token_hint}', { token_hint: s.token_hint }) }}</div></td>
                <td class="px-4 py-2"><span class="rounded px-1.5 py-0.5 text-xs" :class="STATE[s.state]?.[1]">{{ STATE[s.state]?.[0] }}</span></td>
                <td class="px-4 py-2 text-gray-400">{{ s.site?.name || $t('alle') }}</td>
                <td class="px-4 py-2 text-xs text-gray-400">
                  {{ s.version || '–' }}
                  <span v-if="s.capabilities?.includes('vulnerability')" class="ml-1 rounded bg-gray-800 px-1" :title="$t('kann Schwachstellen-Scans')">{{ $t('CVE') }}</span>
                  <span v-if="s.capabilities?.includes('nuclei')" class="ml-1 rounded bg-gray-800 px-1" :title="$t('Nuclei installiert')">{{ $t('Nuclei') }}</span>
                  <div>{{ s.hostname }} <span v-if="s.last_ip">({{ s.last_ip }})</span></div>
                </td>
                <td class="px-4 py-2 text-gray-400">{{ formatDate(s.last_seen_at) }}</td>
                <td class="whitespace-nowrap px-2 py-1 text-right">
                  <template v-if="canManage">
                    <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-amber-400" :title="$t('Neues Enrollment-Token')" :aria-label="$t('Neues Enrollment-Token')" @click="newEnrollment(s)"><KeyRound class="h-4 w-4" /></button>
                    <button v-if="s.state !== 'revoked'" class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-red-400" :title="$t('Sperren')" :aria-label="$t('Sperren')" @click="revoke(s)"><Ban class="h-4 w-4" /></button>
                    <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-red-400" :title="$t('Löschen')" :aria-label="$t('Löschen')" @click="removeSensor(s)"><Trash2 class="h-4 w-4" /></button>
                  </template>
                </td>
              </tr>
              <tr v-if="!sensors.length">
                <td colspan="6" class="px-4 py-3 text-gray-500">{{ $t('Kein eigener Sensor. {p0}', { p0: localSensor ? $t('Scans laufen über den lokalen Sensor „{name}“ ({state}).', { name: localSensor.name, state: STATE[localSensor.state]?.[0] }) : $t('Ohne Sensor sind keine Scans möglich.') }) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- Discovery -->
      <section class="space-y-2">
        <h2 class="text-lg font-medium">{{ $t('Scans') }}</h2>
        <p v-if="!anyAllowed" class="rounded-lg border border-amber-900 bg-amber-950/40 px-3 py-2 text-sm text-amber-300">
          {{ $t('Aktive Scans sind gesperrt: Für diesen Kunden gibt es in Cybertools keinen aktiven Vertrag mit dem Merkmal „Netzwerk-Scan“ (') }}<code>network_scan</code>{{ $t(') bzw. „Schwachstellen-Scan“ (') }}<code>vulnerability_scan</code>).
        </p>
        <form v-else-if="canManage" class="card space-y-3" @submit.prevent="startScan">
          <div class="flex flex-wrap gap-2">
            <label
              v-for="(t, key) in TYPE"
              :key="key"
              class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-1.5 text-sm"
              :class="[scan.type === key ? 'border-blue-500 bg-blue-950/40' : 'border-gray-700', !allowed[key] && 'cursor-not-allowed opacity-50']"
              :title="allowed[key] ? '' : $t('Kein Vertrag mit dem Merkmal {contract}', { contract: t.contract })"
            >
              <input v-model="scan.type" type="radio" :value="key" :disabled="!allowed[key]" class="sr-only" />
              <component :is="key === 'vulnerability' ? Bug : Radar" class="h-4 w-4" /> {{ t.label }}
            </label>
          </div>
          <div>
            <label class="label">{{ $t('IP-Bereiche') }}</label>
            <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
              <label v-for="r in ranges" :key="r.id" class="flex items-center gap-2 text-gray-300">
                <input v-model="scan.ip_range_ids" type="checkbox" :value="r.id" :disabled="r.cidr.includes(':')" />
                <span class="font-mono">{{ r.cidr }}</span><span class="text-gray-500">{{ r.name || (r.vlan ? `VLAN ${r.vlan.vid}` : '') }}</span>
              </label>
              <span v-if="!ranges.length" class="text-gray-500">{{ $t('Noch keine IP-Bereiche dokumentiert (Tab „Netze“).') }}</span>
            </div>
          </div>
          <div class="grid gap-3 md:grid-cols-3">
            <div><label class="label">{{ $t('Weitere Ziele (optional)') }}</label><input v-model="scan.targets" class="input font-mono" placeholder="10.0.10.5 10.0.20.0/28" /></div>
            <div><label class="label">{{ $t('Ausschließen (zusätzlich zur Richtlinie)') }}</label><input v-model="scan.exclude" class="input font-mono" placeholder="10.0.10.200" /></div>
            <div>
              <label class="label">{{ $t('Sensor') }}</label>
              <select v-model="scan.sensor_id" class="input">
                <option value="">{{ $t('automatisch') }}</option>
                <option v-for="s in usableSensors" :key="s.id" :value="s.id">{{ s.name }}</option>
                <option v-if="localSensor" :value="localSensor.id">{{ $t('{name} (lokal)', { name: localSensor.name }) }}</option>
              </select>
            </div>
          </div>
          <div class="flex items-center justify-between gap-2">
            <p class="text-xs text-gray-500">{{ $t('{p0} Ziele müssen in dokumentierten IP-Bereichen liegen; jeder Scan wird protokolliert.', { p0: TYPE[scan.type].hint }) }}</p>
            <button class="btn-primary" :disabled="!scan.ip_range_ids.length && !scan.targets.trim()"><Play class="h-4 w-4" /> {{ $t('Scan starten') }}</button>
          </div>
        </form>

        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Auftrag') }}</th><th class="px-4 py-2">{{ $t('Status') }}</th><th class="px-4 py-2">{{ $t('Sensor') }}</th><th class="px-4 py-2">{{ $t('Ergebnis') }}</th><th class="px-4 py-2">{{ $t('Beauftragt') }}</th><th /></tr></thead>
            <tbody class="divide-y divide-gray-800">
              <template v-for="j in jobs" :key="j.id">
                <tr class="cursor-pointer hover:bg-gray-900/50" @click="toggleJob(j)">
                  <td class="px-4 py-2">
                    <component :is="j.type === 'vulnerability' ? Bug : Radar" class="mr-1 inline h-4 w-4 text-gray-500" /><span class="font-mono text-xs">{{ j.params.targets.join(', ') }}</span>
                    <div class="text-xs text-gray-500">{{ TYPE[j.type]?.label || j.type }}</div>
                  </td>
                  <td class="px-4 py-2" :class="JOB_CLASS[j.status]">{{ JOB_STATUS[j.status] || j.status }}</td>
                  <td class="px-4 py-2 text-gray-400">{{ j.sensor?.name || '–' }}</td>
                  <td class="px-4 py-2 text-xs text-gray-400">
                    <template v-if="j.status === 'done'">
                      {{ $t('{hosts} Hosts ({new_hosts} neu) · {services} Ports', { hosts: j.result.hosts, new_hosts: j.result.new_hosts, services: j.result.services }) }}
                      <div v-if="j.type === 'vulnerability'">{{ $t('{versions} Softwareversion(en) · {nuclei_findings} Nuclei-Treffer', { versions: j.result.versions, nuclei_findings: j.result.nuclei_findings }) }}</div>
                      <div v-if="j.result.warnings?.length" class="text-amber-300">{{ $t('{length} Warnung(en)', { length: j.result.warnings.length }) }}</div>
                    </template>
                    <span v-else-if="j.error" class="text-red-400">{{ j.error }}</span>
                    <template v-else>–</template>
                  </td>
                  <td class="px-4 py-2 text-xs text-gray-400">{{ formatDate(j.created_at) }}<div>{{ j.requested_by }}</div></td>
                  <td class="px-2 py-1 text-right">
                    <button v-if="canManage && ['queued', 'running'].includes(j.status)" class="btn-secondary px-2 py-1 text-xs" @click.stop="cancelJob(j)">{{ $t('Abbrechen') }}</button>
                  </td>
                </tr>
                <tr v-if="openJob?.id === j.id">
                  <td colspan="6" class="bg-gray-950/50 px-4 py-3 text-xs">
                    <div class="mb-2 text-gray-500">
                      {{ $t('{p0} · Rate {max_rate}/s · Top {top_ports} Ports', { p0: openJob.result?.scanner || '', max_rate: openJob.params.max_rate, top_ports: openJob.params.top_ports }) }}
                      <template v-if="openJob.params.exclude?.length"> {{ $t('· ohne {p0}', { p0: openJob.params.exclude.join(', ') }) }}</template>
                      <template v-if="openJob.finished_at"> {{ $t('· fertig {p0}', { p0: formatDate(openJob.finished_at) }) }}</template>
                    </div>
                    <p v-for="w in openJob.result?.warnings || []" :key="w" class="mb-1 text-amber-300">{{ w }}</p>
                    <template v-if="openJob.type === 'vulnerability'">
                      <div class="mb-1 mt-2 flex items-center justify-between text-gray-400">
                        <span>{{ $t('Erkannte Versionen und Nuclei-Treffer') }}</span>
                        <RouterLink :to="{ name: 'customer-security', params: { id }, query: { rule: 'vuln.cve' } }" class="text-blue-400 hover:underline">{{ $t('CVE-Bewertung im Tab Sicherheit') }}</RouterLink>
                      </div>
                      <div v-for="v in openJob.vulnerabilities" :key="v.id" class="flex flex-wrap gap-x-3 border-t border-gray-800 py-1">
                        <span class="w-36 font-mono">{{ v.ip }}{{ v.port ? `:${v.port}` : '' }}</span>
                        <template v-if="v.kind === 'cpe'">
                          <span class="text-gray-300">{{ [v.product, v.version].filter(Boolean).join(' ') || v.name }}</span>
                          <span class="font-mono text-gray-500">{{ v.cpe }}</span>
                        </template>
                        <template v-else>
                          <span class="rounded px-1.5 text-xs" :class="SEVERITY[v.severity]?.class">{{ SEVERITY[v.severity]?.label }}</span>
                          <span class="text-gray-300">{{ v.name }}</span>
                          <span class="truncate text-gray-500">{{ v.matched_at }}</span>
                        </template>
                      </div>
                      <p v-if="!openJob.vulnerabilities.length" class="text-gray-500">{{ $t('Keine Versionen mit CPE und keine Nuclei-Treffer.') }}</p>
                      <div class="mb-1 mt-3 text-gray-400">{{ $t('Hosts') }}</div>
                    </template>
                    <div v-for="h in openJob.hosts" :key="h.id" class="flex flex-wrap gap-x-3 border-t border-gray-800 py-1">
                      <span class="w-28 font-mono">{{ h.ip }}</span>
                      <span class="w-48 truncate text-gray-400">{{ h.device?.name || h.hostname || '–' }}</span>
                      <span class="text-gray-400">{{ (h.services || []).map((s) => `${s.port}/${s.service || '?'}`).join(' ') || $t('keine offenen Ports') }}</span>
                    </div>
                    <p v-if="!openJob.hosts.length" class="text-gray-500">{{ $t('Keine Hosts aus diesem Auftrag.') }}</p>
                  </td>
                </tr>
              </template>
              <tr v-if="!jobs.length"><td colspan="6" class="px-4 py-3 text-gray-500">{{ $t('Noch keine Scans.') }}</td></tr>
            </tbody>
          </table>
        </div>
        <Pager :info="jobsInfo" @page="(p) => { jobsPage = p; loadJobs() }" />
      </section>

      <!-- Gefundene Hosts -->
      <section class="space-y-2">
        <h2 class="text-lg font-medium">{{ $t('Gefundene Hosts') }}</h2>
        <div class="flex flex-wrap items-center gap-2">
          <div class="relative min-w-48 flex-1">
            <Search class="absolute left-3 top-2.5 h-4 w-4 text-gray-500" />
            <input v-model="hostFilter.search" class="input pl-9" :placeholder="$t('IP, Hostname, MAC')" />
          </div>
          <label class="flex items-center gap-2 text-sm text-gray-300"><input v-model="hostFilter.unknown" type="checkbox" /> {{ $t('nur ohne dokumentiertes Gerät') }}</label>
        </div>
        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('IP') }}</th><th class="px-4 py-2">{{ $t('Gerät / Hostname') }}</th><th class="px-4 py-2">{{ $t('MAC / Hersteller') }}</th><th class="px-4 py-2">{{ $t('Offene Ports') }}</th><th class="px-4 py-2">{{ $t('Zuletzt') }}</th></tr></thead>
            <tbody class="divide-y divide-gray-800">
              <tr v-for="h in hosts" :key="h.id">
                <td class="px-4 py-2 font-mono">{{ h.ip }}</td>
                <td class="px-4 py-2">
                  <RouterLink v-if="h.device" :to="{ name: 'device', params: { id: h.device.id } }" class="hover:text-blue-400">{{ h.device.name }}</RouterLink>
                  <span v-else class="text-amber-300" :title="$t('Kein dokumentiertes Gerät')">{{ h.hostname || $t('unbekannt') }}</span>
                </td>
                <td class="px-4 py-2 text-xs text-gray-400"><span class="font-mono">{{ h.mac_address || '–' }}</span><div>{{ h.vendor }}</div></td>
                <td class="px-4 py-2 text-xs text-gray-400">
                  <span v-for="s in h.services" :key="`${s.proto}${s.port}`" class="mr-1 inline-block rounded bg-gray-800 px-1" :title="[s.product, s.version, ...(s.cpe || [])].filter(Boolean).join(' · ')">{{ s.port }}/{{ s.service || '?' }}</span>
                  <span v-if="!h.services?.length">–</span>
                </td>
                <td class="px-4 py-2 text-xs text-gray-400">{{ formatDate(h.last_seen_at) }}</td>
              </tr>
              <tr v-if="!hosts.length"><td colspan="5" class="px-4 py-3 text-gray-500">{{ $t('Keine Hosts.') }}</td></tr>
            </tbody>
          </table>
        </div>
        <Pager :info="hostsInfo" @page="(p) => { hostFilter.page = p; loadHosts() }" />
      </section>

      <!-- Richtlinie -->
      <section class="space-y-2">
        <div class="flex items-center justify-between">
          <h2 class="text-lg font-medium">{{ $t('Scan-Richtlinie') }}</h2>
          <button v-if="canManage && !policyForm" class="btn-secondary" @click="editPolicy(null)">{{ $t('Bearbeiten') }}</button>
        </div>
        <div v-if="!policyForm" class="card space-y-1 text-sm text-gray-400">
          <p v-if="!policies.length">{{ $t('Keine Einschränkungen: Scans jederzeit, Standard-Rate. Ausschlüsse (z. B. Medizintechnik, SPS) hier hinterlegen.') }}</p>
          <div v-for="p in policies" :key="p.id">
            <span class="text-gray-300">{{ siteName(p.site_id) }}:</span>
            {{ p.window_start ? $t('Fenster {from}–{to}', { from: p.window_start, to: p.window_end }) : $t('jederzeit') }}
            · {{ p.max_rate ? $t('{n} Pakete/s', { n: p.max_rate }) : $t('Standard-Rate') }}
            <template v-if="p.top_ports"> {{ $t('· Top {top_ports} Ports', { top_ports: p.top_ports }) }}</template>
            <template v-if="p.exclusions.length"> {{ $t('· ohne') }} <span class="font-mono">{{ p.exclusions.join(', ') }}</span></template>
          </div>
        </div>
        <form v-else class="card grid gap-3 md:grid-cols-4" @submit.prevent="savePolicy">
          <div class="md:col-span-2">
            <label class="label">{{ $t('Gilt für') }}</label>
            <select v-model="policyForm.site_id" class="input"><option :value="null">{{ $t('alle Standorte') }}</option><option v-for="s in sites" :key="s.id" :value="s.id">{{ s.name }}</option></select>
          </div>
          <div><label class="label">{{ $t('Fenster von') }}</label><input v-model="policyForm.window_start" type="time" class="input" /></div>
          <div><label class="label">{{ $t('bis') }}</label><input v-model="policyForm.window_end" type="time" class="input" /></div>
          <div class="md:col-span-2">
            <label class="label">{{ $t('Nie scannen (eine IP bzw. ein Netz je Zeile)') }}</label>
            <textarea v-model="policyForm.exclusions" class="input font-mono" rows="3" placeholder="10.0.30.0/28" />
          </div>
          <div><label class="label">{{ $t('Max. Pakete/s') }}</label><input v-model.number="policyForm.max_rate" type="number" min="1" max="10000" class="input" /></div>
          <div><label class="label">{{ $t('Top-Ports') }}</label><input v-model.number="policyForm.top_ports" type="number" min="1" max="1000" class="input" /></div>
          <div class="flex justify-end gap-2 md:col-span-4">
            <button type="button" class="btn-secondary" @click="policyForm = null">{{ $t('Abbrechen') }}</button>
            <button class="btn-primary">{{ $t('Speichern') }}</button>
          </div>
        </form>
      </section>
    </div>
  </div>
</template>
