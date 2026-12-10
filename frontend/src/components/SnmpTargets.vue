<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Network, Pencil, Plus, RefreshCw, Trash2 } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import { formatDate } from '../utils/network'
import { t } from '../i18n'

const props = defineProps({ customerId: { type: String, required: true } })
const auth = useAuthStore()
const canManage = computed(() => auth.can('integrations.manage'))
const canPoll = computed(() => auth.can('network.write'))

const targets = ref([])
const meta = ref({ modules: {}, auth_protocols: [], priv_protocols: [], interval_minutes: 60 })
const devices = ref([])
const sensors = ref([])
const form = ref(null)
const error = ref('')
const busy = ref({})
let timer = null

const STATUS = { ok: ['OK', 'text-green-400'], partial: [t('Teilweise'), 'text-yellow-400'], failed: [t('Fehler'), 'text-red-400'] }
const JOB = { queued: t('wartet auf Sensor'), running: t('läuft') }

const freeDevices = computed(() => {
  const used = new Set(targets.value.filter((t) => t.id !== form.value?.id).map((t) => t.device?.id))
  return devices.value.filter((d) => !used.has(d.id))
})

async function load() {
  try {
    const { data } = await api.get(`/api/v1/customers/${props.customerId}/snmp-targets`)
    targets.value = data.data
    meta.value = data
  } catch (e) {
    error.value = errorMessage(e)
  }
  // Solange ein Job offen ist, regelmäßig nachladen
  clearTimeout(timer)
  if (targets.value.some((t) => ['queued', 'running'].includes(t.job?.status))) timer = setTimeout(load, 5000)
}

async function loadChoices() {
  const [d, s] = await Promise.all([
    api.get(`/api/v1/customers/${props.customerId}/devices`, { params: { per_page: 500 } }),
    api.get(`/api/v1/customers/${props.customerId}/sensors`),
  ])
  devices.value = d.data.data.filter((x) => !['patchpanel', 'net_outlet', 'coupler'].includes(x.type))
  sensors.value = [...s.data.data, ...(s.data.local ? [s.data.local] : [])].filter((x) => x.state !== 'revoked')
}

function newTarget() {
  loadChoices()
  form.value = { device_id: '', host: '', port: 161, version: '2c', community: '', username: '', auth_protocol: 'SHA', auth_password: '', priv_protocol: 'AES', priv_password: '', modules: Object.keys(meta.value.modules), interval_minutes: null, sensor_id: null, enabled: true }
}
function editTarget(t) {
  loadChoices()
  form.value = {
    id: t.id, device_id: t.device?.id, host: t.host || '', port: t.port, version: t.version, community: '', username: t.username || '',
    auth_protocol: t.auth_protocol || 'SHA', auth_password: '', priv_protocol: t.priv_protocol || 'AES', priv_password: '',
    modules: t.modules || Object.keys(meta.value.modules), interval_minutes: t.interval_minutes, sensor_id: t.sensor?.id || null, enabled: t.enabled,
    has: { community: t.has_community, auth: t.has_auth_password, priv: t.has_priv_password },
  }
}
async function save() {
  const f = form.value
  const all = Object.keys(meta.value.modules)
  const payload = {
    device_id: f.device_id, host: f.host || null, port: Number(f.port) || 161, version: f.version, sensor_id: f.sensor_id || null,
    modules: all.every((m) => f.modules.includes(m)) ? null : f.modules, interval_minutes: f.interval_minutes || null, enabled: f.enabled,
  }
  if (f.version === '2c') payload.community = f.community || null
  else Object.assign(payload, { username: f.username, auth_protocol: f.auth_password || f.has?.auth ? f.auth_protocol : null, auth_password: f.auth_password || null,
    priv_protocol: f.priv_password || f.has?.priv ? f.priv_protocol : null, priv_password: f.priv_password || null })
  error.value = ''
  try {
    if (f.id) await api.patch(`/api/v1/snmp-targets/${f.id}`, payload)
    else await api.post(`/api/v1/customers/${props.customerId}/snmp-targets`, payload)
    form.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function poll(t) {
  busy.value[t.id] = true
  error.value = ''
  try {
    await api.post(`/api/v1/snmp-targets/${t.id}/poll`)
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value[t.id] = false
  }
}
async function remove(item) {
  if (!confirm(t('SNMP-Zugang für „{name}“ entfernen? Die Ist-Daten bleiben erhalten.', { name: item.device?.name }))) return
  await api.delete(`/api/v1/snmp-targets/${item.id}`)
  load()
}

function stats(s) {
  if (!s) return ''
  return [
    t('{n} Ports', { n: s.ports }) + (s.ports_created ? ' ' + t('({n} neu)', { n: s.ports_created }) : ''),
    s.unknown_interfaces ? t('{n} ohne Port', { n: s.unknown_interfaces }) : null,
    s.clients ? t('{n} Clients', { n: s.clients }) : null,
    s.neighbors ? `${s.neighbors} LLDP` : null,
    s.vlan_changes ? t('{vlan_changes} VLAN-Änderungen', { vlan_changes: s.vlan_changes }) : null,
    s.members > 1 ? t('Stack {members}', { members: s.members }) : null,
  ].filter(Boolean).join(' · ')
}

onMounted(load)
onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <section class="space-y-3">
    <div class="flex items-center justify-between">
      <h2 class="flex items-center gap-2 text-lg font-semibold"><Network class="h-5 w-5 text-blue-500" /> {{ $t('SNMP') }}</h2>
      <button v-if="canManage" class="btn-secondary" @click="newTarget"><Plus class="h-4 w-4" /> {{ $t('Gerät') }}</button>
    </div>
    <p class="text-sm text-gray-500">{{ $t('Abfrage über den Sensor (beim Kunden oder lokal), alle {interval_minutes} min bzw. nach eigenem Intervall. Schreibt nur Ist-Werte.', { interval_minutes: meta.interval_minutes }) }}</p>
    <p v-if="error" class="text-sm text-red-400">{{ error }}</p>

    <form v-if="form" class="card grid gap-3 md:grid-cols-2" @submit.prevent="save">
      <select v-model="form.device_id" class="input" required :disabled="!!form.id">
        <option value="" disabled>{{ $t('Gerät wählen (bei Stacks: Stack-Master)') }}</option>
        <option v-for="d in freeDevices" :key="d.id" :value="d.id">{{ d.name }}{{ d.mgmt_ip ? ` · ${d.mgmt_ip}` : '' }}</option>
      </select>
      <div class="flex gap-2">
        <input v-model="form.host" class="input flex-1" :placeholder="$t('Adresse (leer = Management-IP)')" />
        <input v-model="form.port" type="number" min="1" max="65535" class="input w-24" :title="$t('UDP-Port')" />
      </div>
      <select v-model="form.version" class="input">
        <option value="2c">{{ $t('SNMP v2c') }}</option>
        <option value="3">{{ $t('SNMP v3') }}</option>
      </select>
      <input v-if="form.version === '2c'" v-model="form.community" type="password" autocomplete="off" class="input" :placeholder="form.has?.community ? $t('Community (leer = unverändert)') : $t('Community')" :required="!form.has?.community" />
      <template v-else>
        <input v-model="form.username" class="input" :placeholder="$t('Benutzer')" required autocomplete="off" />
        <div class="flex gap-2">
          <select v-model="form.auth_protocol" class="input w-32"><option v-for="p in meta.auth_protocols" :key="p">{{ p }}</option></select>
          <input v-model="form.auth_password" type="password" autocomplete="off" class="input flex-1" :placeholder="form.has?.auth ? $t('Auth-Passwort (leer = unverändert)') : $t('Auth-Passwort (leer = noAuth)')" />
        </div>
        <div class="flex gap-2">
          <select v-model="form.priv_protocol" class="input w-32"><option v-for="p in meta.priv_protocols" :key="p">{{ p }}</option></select>
          <input v-model="form.priv_password" type="password" autocomplete="off" class="input flex-1" :placeholder="form.has?.priv ? $t('Priv-Passwort (leer = unverändert)') : $t('Priv-Passwort (leer = ohne Verschlüsselung)')" />
        </div>
      </template>
      <select v-model="form.sensor_id" class="input">
        <option :value="null">{{ $t('Sensor: automatisch') }}</option>
        <option v-for="s in sensors" :key="s.id" :value="s.id" :disabled="!s.capabilities.includes('snmp')">{{ $t('Sensor: {name}{p1}', { name: s.name, p1: s.capabilities.includes('snmp') ? '' : $t(' (ohne SNMP)') }) }}</option>
      </select>
      <input v-model.number="form.interval_minutes" type="number" min="5" class="input" :placeholder="$t('Intervall in Minuten (Standard {n})', { n: meta.interval_minutes })" />
      <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-400 md:col-span-2">
        <label v-for="(label, key) in meta.modules" :key="key" class="flex items-center gap-1.5">
          <input v-model="form.modules" type="checkbox" :value="key" :disabled="key === 'interfaces'" /> {{ label }}
        </label>
      </div>
      <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="form.enabled" type="checkbox" /> {{ $t('Regelmäßig abfragen') }}</label>
      <div class="flex justify-end gap-2"><button type="button" class="btn-secondary" @click="form = null">{{ $t('Abbrechen') }}</button><button class="btn-primary">{{ $t('Speichern') }}</button></div>
    </form>

    <div v-for="t in targets" :key="t.id" class="card flex flex-wrap items-center justify-between gap-3">
      <div class="min-w-0">
        <div class="font-medium">
          <RouterLink v-if="t.device" :to="{ name: 'device', params: { id: t.device.id } }" class="hover:text-blue-400">{{ t.device.name }}</RouterLink>
          <span class="ml-2 text-sm font-normal text-gray-500">{{ t.address }}{{ t.port !== 161 ? `:${t.port}` : '' }} · v{{ t.version }}{{ t.security_level ? ` ${t.security_level}` : '' }}<template v-if="t.sensor"> · {{ t.sensor.name }}</template><template v-if="!t.enabled"> {{ $t('· pausiert') }}</template></span>
        </div>
        <div v-if="t.system?.descr" class="truncate text-xs text-gray-500" :title="t.system.descr">{{ t.system.name }} · {{ t.system.descr.split(/\r?\n/)[0] }}</div>
        <div class="mt-1 text-sm">
          <template v-if="t.last_poll_at">
            <span :class="STATUS[t.last_status]?.[1]">{{ STATUS[t.last_status]?.[0] || t.last_status }}</span>
            <span class="text-gray-500"> · {{ formatDate(t.last_poll_at) }}<template v-if="t.last_status !== 'failed'"> · {{ stats(t.last_stats) }}</template></span>
          </template>
          <span v-else class="text-gray-500">{{ $t('Noch nicht abgefragt') }}</span>
          <span v-if="JOB[t.job?.status]" class="ml-2 text-blue-400">· {{ JOB[t.job.status] }}</span>
        </div>
        <div v-if="t.last_error" class="whitespace-pre-line text-xs text-gray-500">{{ t.last_error }}</div>
      </div>
      <div class="flex flex-wrap gap-2">
        <button v-if="canPoll" class="btn-secondary" :disabled="busy[t.id] || !!JOB[t.job?.status]" @click="poll(t)"><RefreshCw class="h-4 w-4" :class="(busy[t.id] || JOB[t.job?.status]) && 'animate-spin'" /> {{ $t('Jetzt abfragen') }}</button>
        <template v-if="canManage">
          <button class="btn-secondary" :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')" @click="editTarget(t)"><Pencil class="h-4 w-4" /></button>
          <button class="btn-secondary" :title="$t('Entfernen')" :aria-label="$t('Entfernen')" @click="remove(t)"><Trash2 class="h-4 w-4" /></button>
        </template>
      </div>
    </div>
    <p v-if="!targets.length" class="text-sm text-gray-500">{{ $t('Kein Gerät per SNMP eingebunden.') }}</p>
  </section>
</template>
