<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Eye, KeyRound, Pencil, Play, Plus, Terminal, Trash2, X } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { formatDate } from '../utils/network'
import { t } from '../i18n'

const props = defineProps({
  deviceId: { type: String, required: true },
  customerId: { type: String, required: true },
  ports: { type: Array, default: () => [] },
})

const state = ref(null)
const error = ref('')
const notice = ref('')
const targetForm = ref(null)
const plan = ref(null)
const preview = ref(null)
const strategy = ref('')
const openChange = ref(null)
const sensors = ref([])
const busy = ref(false)
let timer = null

const target = computed(() => state.value?.data)
const can = computed(() => state.value?.can || {})
const templates = computed(() => state.value?.templates || {})
const open = computed(() => (state.value?.changes || []).filter((c) => ['pending', 'queued'].includes(c.status)))
// Rollout-Änderungen laufen über den Rollout (Kunden-Tab „Automation“), nicht über „Alle ausführen“
const pending = computed(() => open.value.filter((c) => c.status === 'pending' && !c.batch))
const history = computed(() => (state.value?.changes || []).filter((c) => !['pending', 'queued', 'cancelled'].includes(c.status)))
const jobOpen = computed(() => ['queued', 'running'].includes(target.value?.job?.status))
const templateVars = computed(() => (plan.value?.from_expected ? {} : templates.value[plan.value?.template]?.variables || {}))

const STATUS_CLASS = {
  pending: 'text-blue-300', queued: 'text-blue-400', done: 'text-green-400', failed: 'text-red-400', skipped: 'text-gray-400',
  discarded: 'text-amber-400', rolled_back: 'text-amber-400', rollback_failed: 'text-red-400',
}
const RUN = { ok: [t('erfolgreich'), 'text-green-400'], partial: [t('teilweise'), 'text-amber-400'], failed: [t('fehlgeschlagen'), 'text-red-400'] }
const JOB = { queued: t('wartet auf Sensor'), running: t('läuft') }

async function load() {
  try {
    state.value = (await api.get(`/api/v1/devices/${props.deviceId}/automation`)).data
    if (!strategy.value) strategy.value = target.value?.effective_strategy || 'stop'
  } catch (e) {
    error.value = errorMessage(e)
  }
  clearTimeout(timer)
  if (jobOpen.value || open.value.some((c) => c.status === 'queued')) timer = setTimeout(load, 4000)
}

// --- Zugang
async function editTarget() {
  const t = target.value
  targetForm.value = t && !state.value.inherited
    ? { profile: t.profile, host: t.host || '', port: t.port, username: t.username, auth_method: t.auth_method, password: '', private_key: '', passphrase: '',
        sensor_id: t.sensor?.id || null, strategy: t.strategy || '', save: t.save, backup: t.backup, has: { password: t.has_password, key: t.has_private_key, passphrase: t.has_passphrase }, existing: true }
    : { profile: Object.keys(state.value.profiles)[0], host: '', port: 22, username: '', auth_method: 'password', password: '', private_key: '', passphrase: '', sensor_id: null, strategy: '', save: true, backup: true, has: {} }
  const s = await api.get(`/api/v1/customers/${props.customerId}/sensors`)
  sensors.value = [...s.data.data, ...(s.data.local ? [s.data.local] : [])].filter((x) => x.state !== 'revoked')
}
async function saveTarget(extra = {}) {
  const f = targetForm.value
  const payload = f
    ? { profile: f.profile, host: f.host || null, port: Number(f.port) || 22, username: f.username, auth_method: f.auth_method, sensor_id: f.sensor_id || null,
        strategy: f.strategy || null, save: f.save, backup: f.backup, ...(f.auth_method === 'password' ? { password: f.password || null } : { private_key: f.private_key || null, passphrase: f.passphrase || null }) }
    : {}
  error.value = ''
  try {
    await api.put(`/api/v1/devices/${props.deviceId}/automation`, { ...payload, ...extra })
    targetForm.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function removeTarget() {
  if (!confirm(t('SSH-Zugang entfernen? Vorgemerkte Änderungen bleiben erhalten.'))) return
  await api.delete(`/api/v1/devices/${props.deviceId}/automation`)
  load()
}
function resetHostKey() {
  if (confirm(t('Gespeicherten Host-Key verwerfen? Beim nächsten Kontakt wird der dann gemeldete Schlüssel übernommen.'))) saveTarget({ reset_host_key: true })
}

// --- Änderung planen
function planFor(port = null) {
  const first = Object.keys(templates.value)[0]
  plan.value = { template: port ? 'set_port_pvid' : first, port_id: port?.id || '', variables: {}, from_expected: false }
  preview.value = null
  if (port) setTimeout(() => document.getElementById('automation-plan')?.scrollIntoView({ behavior: 'smooth', block: 'center' }), 50)
}
// PoE-Neustart (#14): direkt ausführen, Ergebnis erscheint in der Liste der Änderungen
const canPoeCycle = computed(() => !!target.value && can.value.execute && 'poe_cycle' in templates.value)
async function poeCycle(port) {
  if (!confirm(t('PoE an „{name}“ für 5 Sekunden abschalten und wieder einschalten? Das angeschlossene Gerät (z. B. AP, Telefon, Kamera) startet neu.', { name: port.name }))) return false
  error.value = ''
  notice.value = ''
  try {
    const { data } = await api.post(`/api/v1/devices/${props.deviceId}/automation/changes`, { template: 'poe_cycle', port_id: port.id, execute: true })
    notice.value = t('PoE-Neustart für {name} an den Sensor übergeben.', { name: port.name }) + (data.warnings?.length ? ' ' + data.warnings.join(' ') : '')
    return true
  } catch (e) {
    error.value = errorMessage(e)
    document.getElementById('automation')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
    return false
  } finally {
    load()
  }
}
defineExpose({ planFor, poeCycle, canPoeCycle, available: computed(() => !!target.value && can.value.execute) })
watch(() => [plan.value?.template, plan.value?.port_id, plan.value?.from_expected], () => { preview.value = null })

function body() {
  const p = plan.value
  const vars = Object.fromEntries(Object.entries(p.variables).filter(([k, v]) => v !== '' && v !== null && k in templateVars.value))
  return p.from_expected ? { from_expected: true, port_id: p.port_id } : { template: p.template, port_id: p.port_id || null, variables: vars }
}
async function showPreview() {
  error.value = ''
  notice.value = ''
  try {
    preview.value = (await api.post(`/api/v1/devices/${props.deviceId}/automation/preview`, body())).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function submit(execute) {
  error.value = ''
  notice.value = ''
  busy.value = true
  try {
    const { data } = await api.post(`/api/v1/devices/${props.deviceId}/automation/changes`, { ...body(), execute, strategy: execute ? strategy.value : undefined })
    notice.value = execute ? t('An den Sensor übergeben.') : t('Vorgemerkt.')
    if (data.warnings?.length) notice.value += ' ' + data.warnings.join(' ')
    plan.value = null
    preview.value = null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
    load()
  }
}
async function executeAll() {
  if (!confirm(t('{length} vorgemerkte Änderung(en) jetzt auf dem Gerät ausführen?', { length: pending.value.length }))) return
  error.value = ''
  notice.value = ''
  try {
    await api.post(`/api/v1/devices/${props.deviceId}/automation/execute`, { strategy: strategy.value })
    notice.value = t('An den Sensor übergeben.')
  } catch (e) {
    error.value = errorMessage(e)
  }
  load()
}
async function cancel(c) {
  await api.delete(`/api/v1/automation-changes/${c.id}`)
  load()
}
const portName = (id) => props.ports.find((p) => p.id === id)?.name

onMounted(load)
onBeforeUnmount(() => clearTimeout(timer))
watch(() => props.deviceId, load)
</script>

<template>
  <section v-if="state" id="automation" class="space-y-3">
    <div class="flex items-center justify-between">
      <h2 class="flex items-center gap-2 text-lg font-semibold"><Terminal class="h-5 w-5 text-blue-500" /> {{ $t('SSH-Automation') }}</h2>
      <div class="flex gap-2">
        <button v-if="target && can.execute && !plan" class="btn-secondary" @click="planFor()"><Plus class="h-4 w-4" /> {{ $t('Änderung') }}</button>
        <button v-if="can.manage && !targetForm && !state.inherited" class="btn-secondary" @click="editTarget"><component :is="target ? Pencil : Plus" class="h-4 w-4" /> {{ $t('Zugang') }}</button>
      </div>
    </div>
    <p v-if="error" class="whitespace-pre-line text-sm text-red-400">{{ error }}</p>
    <p v-if="notice" class="text-sm text-green-400">{{ notice }}</p>

    <!-- Zugang -->
    <div v-if="target && !targetForm" class="card flex flex-wrap items-start justify-between gap-3 text-sm">
      <div class="space-y-1">
        <div>
          <span class="font-medium">{{ target.username }}@{{ target.address }}{{ target.port !== 22 ? `:${target.port}` : '' }}</span>
          <span class="text-gray-500"> · {{ target.profile_label }} · {{ target.auth_method === 'key' ? $t('Schlüssel') : $t('Passwort') }}<template v-if="target.sensor"> · {{ target.sensor.name }}</template></span>
          <span v-if="state.inherited" class="text-gray-500"> {{ $t('· über {name} (Stack)', { name: target.device.name }) }}</span>
        </div>
        <div class="flex items-center gap-1 text-xs text-gray-500">
          <KeyRound class="h-3.5 w-3.5" />
          <span v-if="target.host_key" class="font-mono">{{ target.host_key }}</span>
          <span v-else>{{ $t('Host-Key wird beim ersten Kontakt gespeichert') }}</span>
        </div>
        <div v-if="target.last_run_at">
          {{ $t('Letzte Ausführung:') }} <span :class="RUN[target.last_status]?.[1]">{{ RUN[target.last_status]?.[0] || target.last_status }}</span>
          <span class="text-gray-500"> · {{ formatDate(target.last_run_at) }}</span>
          <span v-if="target.job?.result?.saved" class="text-gray-500"> {{ $t('· gespeichert') }}</span>
        </div>
        <div v-if="JOB[target.job?.status]" class="text-blue-400">{{ JOB[target.job.status] }} …</div>
        <div v-if="target.last_error" class="whitespace-pre-line text-xs text-gray-500">{{ target.last_error }}</div>
      </div>
      <div v-if="can.manage && !state.inherited" class="flex gap-2">
        <button v-if="target.host_key" class="btn-secondary" :title="$t('Host-Key zurücksetzen')" :aria-label="$t('Host-Key zurücksetzen')" @click="resetHostKey"><KeyRound class="h-4 w-4" /></button>
        <button class="btn-secondary" :title="$t('Entfernen')" :aria-label="$t('Entfernen')" @click="removeTarget"><Trash2 class="h-4 w-4" /></button>
      </div>
    </div>
    <p v-else-if="!target && !targetForm" class="text-sm text-gray-500">
      {{ $t('Kein SSH-Zugang. Änderungen laufen über den Sensor beim Kunden; der Master verbindet sich nie selbst mit dem Gerät.') }}
    </p>

    <form v-if="targetForm" class="card grid gap-3 md:grid-cols-2" @submit.prevent="saveTarget()">
      <select v-model="targetForm.profile" class="input" required>
        <option v-for="(l, k) in state.profiles" :key="k" :value="k">{{ l }}</option>
      </select>
      <div class="flex gap-2">
        <input v-model="targetForm.host" class="input flex-1" :placeholder="$t('Adresse (leer = Management-IP)')" />
        <input v-model="targetForm.port" type="number" min="1" max="65535" class="input w-24" :title="$t('SSH-Port')" />
      </div>
      <input v-model="targetForm.username" class="input" :placeholder="$t('Benutzer')" required autocomplete="off" />
      <select v-model="targetForm.auth_method" class="input">
        <option value="password">{{ $t('Anmeldung mit Passwort') }}</option>
        <option value="key">{{ $t('Anmeldung mit Schlüssel') }}</option>
      </select>
      <input v-if="targetForm.auth_method === 'password'" v-model="targetForm.password" type="password" autocomplete="new-password" class="input md:col-span-2"
        :placeholder="targetForm.has.password ? $t('Passwort (leer = unverändert)') : $t('Passwort')" :required="!targetForm.has.password" />
      <template v-else>
        <textarea v-model="targetForm.private_key" rows="3" class="input font-mono text-xs md:col-span-2" autocomplete="off"
          :placeholder="targetForm.has.key ? $t('Privater Schlüssel (leer = unverändert)') : '-----BEGIN OPENSSH PRIVATE KEY-----'" :required="!targetForm.has.key" />
        <input v-model="targetForm.passphrase" type="password" autocomplete="new-password" class="input" :placeholder="targetForm.has.passphrase ? $t('Passphrase (leer = unverändert)') : $t('Passphrase (optional)')" />
      </template>
      <select v-model="targetForm.sensor_id" class="input">
        <option :value="null">{{ $t('Sensor: automatisch') }}</option>
        <option v-for="s in sensors" :key="s.id" :value="s.id" :disabled="!s.capabilities.includes('automation')">{{ $t('Sensor: {name}{p1}', { name: s.name, p1: s.capabilities.includes('automation') ? '' : $t(' (ohne SSH)') }) }}</option>
      </select>
      <select v-model="targetForm.strategy" class="input">
        <option value="">{{ $t('Fehlerstrategie: Standard') }}</option>
        <option v-for="(l, k) in state.strategies" :key="k" :value="k">{{ l }}</option>
      </select>
      <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="targetForm.save" type="checkbox" /> {{ $t('Konfiguration nach Änderungen speichern') }}</label>
      <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="targetForm.backup" type="checkbox" /> {{ $t('Konfiguration nachts sichern') }}</label>
      <div class="flex justify-end gap-2 md:col-span-2"><button type="button" class="btn-secondary" @click="targetForm = null">{{ $t('Abbrechen') }}</button><button class="btn-primary">{{ $t('Speichern') }}</button></div>
    </form>

    <!-- Änderung planen -->
    <form v-if="plan" id="automation-plan" class="card space-y-3" @submit.prevent="showPreview">
      <div class="flex items-center justify-between">
        <h3 class="font-medium">{{ $t('Änderung planen') }}</h3>
        <button type="button" class="text-gray-500 hover:text-white" :title="$t('Schließen')" :aria-label="$t('Schließen')" @click="plan = null"><X class="h-4 w-4" /></button>
      </div>
      <div class="grid gap-3 md:grid-cols-2">
        <select v-model="plan.port_id" class="input">
          <option value="">{{ $t('ohne Port (Interface von Hand)') }}</option>
          <option v-for="p in ports" :key="p.id" :value="p.id">{{ p.name }}{{ p.observed?.name && p.observed.name !== p.name ? $t(' („{name}“)', { name: p.observed.name }) : '' }}</option>
        </select>
        <select v-model="plan.template" class="input" :disabled="plan.from_expected">
          <option v-for="(t, k) in templates" :key="k" :value="k">{{ t.label }}{{ t.rollback ? '' : $t(' (ohne Rückbau)') }}</option>
        </select>
        <label v-if="plan.port_id" class="flex items-center gap-2 text-sm text-gray-400 md:col-span-2">
          <input v-model="plan.from_expected" type="checkbox" /> {{ $t('Soll-VLANs des Ports übernehmen (Access bzw. Trunk automatisch)') }}
        </label>
        <template v-for="(v, name) in templateVars" :key="name">
          <input v-model="plan.variables[name]" class="input" :type="v.type === 'vlan' ? 'number' : 'text'" :min="v.type === 'vlan' ? 1 : undefined" :max="v.type === 'vlan' ? 4094 : undefined"
            :placeholder="`${v.label}${(name === 'interface' || name === 'description') && plan.port_id ? $t(' (leer = aus dem Port)') : v.required ? '' : $t(' (optional)')}${v.type === 'vlan_list' ? $t(', z. B. 10,20,30-40') : ''}`"
            :required="v.required && !(plan.port_id && (name === 'interface' || name === 'description'))" />
        </template>
      </div>
      <div class="flex flex-wrap items-center justify-end gap-2">
        <button class="btn-secondary"><Eye class="h-4 w-4" /> {{ $t('Vorschau') }}</button>
      </div>
      <div v-if="preview" class="space-y-2">
        <p v-for="w in preview.warnings" :key="w" class="text-sm text-amber-400">{{ w }}</p>
        <div class="grid gap-3 md:grid-cols-2">
          <div>
            <div class="label">{{ $t('Sitzung auf dem Gerät') }}</div>
            <pre class="overflow-x-auto rounded bg-gray-950 p-2 text-xs text-gray-300"><template v-for="cmd in preview.session" :key="cmd"><span :class="preview.commands.includes(cmd) ? 'text-white' : 'text-gray-500'">{{ cmd }}</span>
</template></pre>
          </div>
          <div>
            <div class="label">{{ $t('Rückbau') }}</div>
            <pre v-if="preview.rollback.length" class="overflow-x-auto rounded bg-gray-950 p-2 text-xs text-gray-400">{{ preview.rollback.join('\n') }}</pre>
            <p v-else class="text-sm text-gray-500">{{ $t('keiner') }}</p>
          </div>
        </div>
        <div class="flex flex-wrap items-center justify-end gap-2">
          <select v-model="strategy" class="input w-auto text-sm"><option v-for="(l, k) in state.strategies" :key="k" :value="k">{{ l }}</option></select>
          <button type="button" class="btn-secondary" :disabled="busy" @click="submit(false)">{{ $t('Vormerken') }}</button>
          <button type="button" class="btn-primary" :disabled="busy || jobOpen" @click="submit(true)"><Play class="h-4 w-4" /> {{ $t('Sofort ausführen') }}</button>
        </div>
      </div>
    </form>

    <!-- Warteschlange -->
    <div v-if="open.length" class="card space-y-2">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="font-medium">{{ $t('Vorgemerkt') }} <span class="text-sm font-normal text-gray-500">({{ open.length }})</span></h3>
        <div v-if="can.execute && pending.length" class="flex items-center gap-2">
          <select v-model="strategy" class="input w-auto text-sm"><option v-for="(l, k) in state.strategies" :key="k" :value="k">{{ l }}</option></select>
          <button class="btn-primary" :disabled="jobOpen" @click="executeAll"><Play class="h-4 w-4" /> {{ $t('Alle ausführen') }}</button>
        </div>
      </div>
      <div v-for="c in open" :key="c.id" class="flex items-start justify-between gap-3 border-t border-gray-800 pt-2 text-sm">
        <div class="min-w-0">
          <span class="font-medium">{{ c.template_label }}</span>
          <span v-if="c.port" class="text-gray-400"> · {{ c.port.name }}</span>
          <span :class="STATUS_CLASS[c.status]"> · {{ state.statuses[c.status] }}</span>
          <RouterLink v-if="c.batch" :to="{ name: 'customer-automation', params: { id: customerId }, query: { batch: c.batch.id } }" class="text-blue-400 hover:underline"> {{ $t('· Rollout „{name}“', { name: c.batch.name }) }}</RouterLink>
          <span class="text-gray-500"> · {{ c.requested_by }}, {{ formatDate(c.created_at) }}</span>
          <div class="truncate font-mono text-xs text-gray-500" :title="c.commands.join('\n')">{{ c.commands.join(' ⏎ ') }}</div>
          <div v-if="c.error" class="text-xs text-red-400">{{ c.error }}</div>
        </div>
        <button v-if="can.execute && c.status === 'pending' && !c.batch" class="btn-secondary" :title="$t('Entfernen')" :aria-label="$t('Entfernen')" @click="cancel(c)"><Trash2 class="h-4 w-4" /></button>
      </div>
    </div>

    <!-- Verlauf -->
    <div v-if="history.length" class="card space-y-1 text-sm">
      <h3 class="font-medium">{{ $t('Verlauf') }} <span class="text-sm font-normal text-gray-500">{{ $t('(30 Tage)') }}</span></h3>
      <div v-for="c in history" :key="c.id" class="border-t border-gray-800 pt-1">
        <button class="w-full text-left" @click="openChange = openChange === c.id ? null : c.id">
          <span :class="STATUS_CLASS[c.status]">{{ state.statuses[c.status] }}</span>
          <span> · {{ c.template_label }}</span>
          <span v-if="c.port" class="text-gray-400"> · {{ c.port.name || portName(c.port.id) }}</span>
          <span class="text-gray-500"> · {{ formatDate(c.executed_at || c.created_at) }}<template v-if="c.executed_by"> · {{ c.executed_by }}</template></span>
        </button>
        <div v-if="c.error && openChange !== c.id" class="truncate text-xs text-red-400">{{ c.error }}</div>
        <div v-if="openChange === c.id" class="mt-1 space-y-1">
          <pre class="overflow-x-auto rounded bg-gray-950 p-2 text-xs"><template v-for="(r, i) in c.result?.commands || c.commands.map((command) => ({ command }))" :key="i"><span :class="{ ok: 'text-gray-300', error: 'text-red-400', skipped: 'text-gray-600' }[r.status] || 'text-gray-400'">{{ r.status === 'skipped' ? '· ' : '> ' }}{{ r.command }}</span>
<span v-if="r.output" class="text-gray-500">{{ r.output }}
</span></template></pre>
          <template v-if="c.result?.rollback?.length">
            <div class="label">{{ $t('Rückbau') }}</div>
            <pre class="overflow-x-auto rounded bg-gray-950 p-2 text-xs"><template v-for="(r, i) in c.result.rollback" :key="i"><span :class="r.status === 'ok' ? 'text-gray-300' : 'text-red-400'">&gt; {{ r.command }}</span>
<span v-if="r.output" class="text-gray-500">{{ r.output }}
</span></template></pre>
          </template>
        </div>
      </div>
    </div>
  </section>
</template>
