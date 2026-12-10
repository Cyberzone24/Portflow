<script setup>
import { computed, onMounted, ref } from 'vue'
import { ExternalLink, MapPin, Pencil, Plus, RefreshCw, Router, Star, Trash2, Wifi } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import FeatureBadges from '../components/FeatureBadges.vue'
import CustomerTabs from '../components/CustomerTabs.vue'
import SnmpTargets from '../components/SnmpTargets.vue'
import { formatDate } from '../utils/network'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const auth = useAuthStore()

const customer = ref(null)
const consoles = ref([])
const error = ref('')
const siteForm = ref(null) // { id?, name, street, zip_code, city, country, notes, is_primary }
const consoleForm = ref(null)
const testResults = ref({})
const syncing = ref({})
const canSync = computed(() => auth.can('network.write'))

const canManageSites = computed(() => customer.value?.can?.manage_sites)
const canManageIntegrations = computed(() => auth.can('integrations.manage'))

async function load() {
  error.value = ''
  try {
    const [c, u] = await Promise.all([
      api.get(`/api/v1/customers/${props.id}`),
      api.get(`/api/v1/customers/${props.id}/unifi-consoles`),
    ])
    customer.value = c.data.data
    consoles.value = u.data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function newSite() {
  siteForm.value = { name: '', street: '', zip_code: '', city: '', country: 'DE', notes: '', is_primary: false }
}
function editSite(site) {
  siteForm.value = { ...site }
}
async function saveSite() {
  const f = siteForm.value
  const payload = { name: f.name, street: f.street || null, zip_code: f.zip_code || null, city: f.city || null, country: f.country || null, notes: f.notes || null, is_primary: !!f.is_primary }
  try {
    if (f.id) await api.patch(`/api/v1/sites/${f.id}`, payload)
    else await api.post(`/api/v1/customers/${customer.value.id}/sites`, payload)
    siteForm.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function deleteSite(site) {
  if (!confirm(t('Standort „{name}“ löschen?', { name: site.name }))) return
  try {
    await api.delete(`/api/v1/sites/${site.id}`)
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function newConsole() {
  consoleForm.value = { name: '', mode: 'cloud', console_id: '', base_url: '', api_key: '', verify_tls: true, unifi_site: '', sync_enabled: true, site_id: null }
}
function editConsole(c) {
  consoleForm.value = { ...c, api_key: '' }
}
async function saveConsole() {
  const f = consoleForm.value
  const payload = { name: f.name, mode: f.mode, console_id: f.console_id || null, base_url: f.base_url || null, verify_tls: f.verify_tls, unifi_site: f.unifi_site || null, sync_enabled: f.sync_enabled, site_id: f.site_id || null }
  if (f.api_key) payload.api_key = f.api_key
  try {
    if (f.id) await api.patch(`/api/v1/unifi-consoles/${f.id}`, payload)
    else await api.post(`/api/v1/customers/${customer.value.id}/unifi-consoles`, payload)
    consoleForm.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function syncConsole(c) {
  syncing.value[c.id] = true
  try {
    await api.post(`/api/v1/unifi-consoles/${c.id}/sync`)
  } catch (e) {
    if (e.response?.status !== 502) error.value = errorMessage(e)
  } finally {
    syncing.value[c.id] = false
    load()
  }
}
const SYNC_STATUS = { ok: [t('Abgleich ok'), 'text-green-400'], partial: [t('Abgleich mit Einschränkungen'), 'text-amber-400'], failed: [t('Abgleich fehlgeschlagen'), 'text-red-400'] }
function syncStats(s) {
  if (!s) return ''
  return [t('{n} Geräte', { n: s.devices }), s.devices_created && t('{n} neu', { n: s.devices_created }), t('{n} Ports', { n: s.ports }), s.neighbors && t('{n} Nachbarn', { n: s.neighbors }), s.clients && t('{n} Clients', { n: s.clients }), s.api === 'official' && t('offizielle API')]
    .filter(Boolean).join(' · ')
}
async function testConsole(c) {
  testResults.value[c.id] = { busy: true }
  try {
    const { data } = await api.post(`/api/v1/unifi-consoles/${c.id}/test`)
    testResults.value[c.id] = data
  } catch (e) {
    testResults.value[c.id] = { ok: false, error: errorMessage(e) }
  }
}
async function deleteConsole(c) {
  if (!confirm(t('Konsole „{name}“ entfernen?', { name: c.name }))) return
  await api.delete(`/api/v1/unifi-consoles/${c.id}`)
  load()
}

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <CustomerTabs :customer-id="id" />
    <p v-if="error" class="rounded-lg border border-red-900 bg-red-950/50 px-3 py-2 text-sm text-red-300">{{ error }}</p>

    <template v-if="customer">
      <div class="card flex flex-wrap items-start justify-between gap-4">
        <div>
          <div class="text-sm text-gray-400">
            {{ [customer.address.street, [customer.address.zip_code, customer.address.city].filter(Boolean).join(' ')].filter(Boolean).join(', ') || $t('Keine Anschrift') }}
          </div>
          <div v-if="customer.features.length" class="mt-3"><FeatureBadges :features="customer.features" /></div>
        </div>
        <div class="flex flex-col items-end gap-2 text-sm">
          <span v-if="customer.archived_at" class="rounded bg-gray-800 px-2 py-1 text-gray-400">{{ $t('archiviert') }}</span>
          <a v-if="customer.cybertools?.url" :href="customer.cybertools.url" target="_blank" rel="noopener" class="btn-secondary">
            <ExternalLink class="h-4 w-4" /> {{ $t('In Cybertools öffnen') }}
          </a>
          <span class="text-xs text-gray-500">{{ $t('Quelle: {p0}', { p0: customer.source === 'cybertools' ? 'Cybertools' : $t('lokal') }) }}</span>
        </div>
      </div>

      <section class="space-y-3">
        <div class="flex items-center justify-between">
          <h2 class="flex items-center gap-2 text-lg font-semibold"><MapPin class="h-5 w-5 text-blue-500" /> {{ $t('Standorte') }}</h2>
          <button v-if="canManageSites" class="btn-secondary" @click="newSite"><Plus class="h-4 w-4" /> {{ $t('Standort') }}</button>
        </div>

        <form v-if="siteForm" class="card grid gap-3 md:grid-cols-3" @submit.prevent="saveSite">
          <input v-model="siteForm.name" class="input" :placeholder="$t('Name, z. B. Hauptgebäude')" required />
          <input v-model="siteForm.street" class="input" :placeholder="$t('Straße')" />
          <div class="flex gap-2"><input v-model="siteForm.zip_code" class="input w-28" :placeholder="$t('PLZ')" /><input v-model="siteForm.city" class="input" :placeholder="$t('Ort')" /></div>
          <textarea v-model="siteForm.notes" class="input md:col-span-2" rows="2" :placeholder="$t('Hinweise (Zugang, Ansprechpartner vor Ort …)')" />
          <div class="flex items-center justify-between gap-2">
            <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="siteForm.is_primary" type="checkbox" /> {{ $t('Hauptstandort') }}</label>
            <div class="flex gap-2"><button type="button" class="btn-secondary" @click="siteForm = null">{{ $t('Abbrechen') }}</button><button class="btn-primary">{{ $t('Speichern') }}</button></div>
          </div>
        </form>

        <div class="grid gap-3 md:grid-cols-2">
          <div v-for="site in customer.sites" :key="site.id" class="card">
            <div class="flex items-start justify-between gap-2">
              <div>
                <div class="flex items-center gap-2 font-medium">
                  {{ site.name }} <Star v-if="site.is_primary" class="h-4 w-4 text-amber-500" :title="$t('Hauptstandort')" />
                </div>
                <div class="text-sm text-gray-400">{{ [site.street, [site.zip_code, site.city].filter(Boolean).join(' ')].filter(Boolean).join(', ') || '–' }}</div>
                <div v-if="site.source === 'customer_address'" class="mt-1 text-xs text-gray-500">{{ customer.source === 'cybertools' ? $t('Anschrift aus Cybertools') : $t('Anschrift des Kunden') }}</div>
                <p v-if="site.notes" class="mt-2 whitespace-pre-line text-sm text-gray-400">{{ site.notes }}</p>
              </div>
              <div v-if="canManageSites" class="flex gap-1">
                <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-amber-400" :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')" @click="editSite(site)"><Pencil class="h-4 w-4" /></button>
                <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-red-400" :title="$t('Löschen')" :aria-label="$t('Löschen')" @click="deleteSite(site)"><Trash2 class="h-4 w-4" /></button>
              </div>
            </div>
          </div>
          <p v-if="!customer.sites.length" class="text-sm text-gray-500">{{ $t('Noch keine Standorte.') }}</p>
        </div>
      </section>

      <section class="space-y-3">
        <div class="flex items-center justify-between">
          <h2 class="flex items-center gap-2 text-lg font-semibold"><Wifi class="h-5 w-5 text-blue-500" /> {{ $t('UniFi-Konsolen') }}</h2>
          <button v-if="canManageIntegrations" class="btn-secondary" @click="newConsole"><Plus class="h-4 w-4" /> {{ $t('Konsole') }}</button>
        </div>

        <form v-if="consoleForm" class="card grid gap-3 md:grid-cols-2" @submit.prevent="saveConsole">
          <input v-model="consoleForm.name" class="input" :placeholder="$t('Name, z. B. UDM Pro Büro')" required />
          <select v-model="consoleForm.mode" class="input">
            <option value="cloud">{{ $t('Cloud Connector (api.ui.com, keine Portfreigabe)') }}</option>
            <option value="local">{{ $t('Lokal (direkte Adresse)') }}</option>
          </select>
          <input v-if="consoleForm.mode === 'cloud'" v-model="consoleForm.console_id" class="input" :placeholder="$t('Konsolen-ID aus dem Site Manager')" required />
          <input v-else v-model="consoleForm.base_url" class="input" :placeholder="$t('https://192.168.1.1')" required />
          <input v-model="consoleForm.api_key" type="password" class="input" autocomplete="off" :placeholder="consoleForm.id ? $t('API-Key (leer = unverändert)') : consoleForm.mode === 'cloud' ? $t('Site-Manager-API-Key') : $t('API-Key (Network → Integrations)')" :required="!consoleForm.id" />
          <input v-model="consoleForm.unifi_site" class="input" :placeholder="$t('UniFi-Site (leer = einzige bzw. „default“)')" />
          <select v-model="consoleForm.site_id" class="input">
            <option :value="null">{{ $t('Standort für neue Geräte: –') }}</option>
            <option v-for="s in customer.sites" :key="s.id" :value="s.id">{{ $t('Standort für neue Geräte: {name}', { name: s.name }) }}</option>
          </select>
          <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="consoleForm.sync_enabled" type="checkbox" /> {{ $t('Regelmäßig abgleichen') }}</label>
          <label v-if="consoleForm.mode === 'local'" class="flex items-center gap-2 text-sm text-gray-400"><input v-model="consoleForm.verify_tls" type="checkbox" /> {{ $t('TLS-Zertifikat prüfen') }}</label>
          <div class="flex justify-end gap-2 md:col-span-2"><button type="button" class="btn-secondary" @click="consoleForm = null">{{ $t('Abbrechen') }}</button><button class="btn-primary">{{ $t('Speichern') }}</button></div>
        </form>

        <div v-for="c in consoles" :key="c.id" class="card flex flex-wrap items-center justify-between gap-3">
          <div>
            <div class="flex items-center gap-2 font-medium"><Router class="h-4 w-4 text-gray-400" /> {{ c.name }}</div>
            <div class="text-sm text-gray-400">{{ c.mode === 'cloud' ? $t('Cloud Connector · {id}', { id: c.console_id }) : c.base_url }}<template v-if="c.unifi_site"> {{ $t('· Site {unifi_site}', { unifi_site: c.unifi_site }) }}</template><template v-if="!c.sync_enabled"> {{ $t('· Abgleich aus') }}</template></div>
            <div v-if="c.last_sync_at" class="mt-1 text-sm">
              <span :class="SYNC_STATUS[c.last_sync_status]?.[1]">{{ SYNC_STATUS[c.last_sync_status]?.[0] || c.last_sync_status }}</span>
              <span class="text-gray-500"> · {{ formatDate(c.last_sync_at) }}<template v-if="c.last_sync_status !== 'failed'"> · {{ syncStats(c.last_sync_stats) }}</template></span>
              <div v-if="c.last_sync_error" class="whitespace-pre-line text-xs text-gray-500">{{ c.last_sync_error }}</div>
            </div>
            <div v-if="testResults[c.id] && !testResults[c.id].busy" class="mt-1 text-sm" :class="testResults[c.id].ok ? 'text-green-400' : 'text-red-400'">
              {{ testResults[c.id].ok ? $t('Verbunden · Network {version} · {sites} Site(s)', { version: testResults[c.id].application_version, sites: testResults[c.id].sites }) : testResults[c.id].error }}
            </div>
          </div>
          <div class="flex flex-wrap gap-2">
            <button v-if="canSync" class="btn-secondary" :disabled="syncing[c.id]" @click="syncConsole(c)"><RefreshCw class="h-4 w-4" :class="syncing[c.id] && 'animate-spin'" /> {{ $t('Jetzt abgleichen') }}</button>
            <template v-if="canManageIntegrations">
              <button class="btn-secondary" :disabled="testResults[c.id]?.busy" @click="testConsole(c)">{{ $t('Verbindung testen') }}</button>
              <button class="btn-secondary" :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')" @click="editConsole(c)"><Pencil class="h-4 w-4" /></button>
              <button class="btn-secondary" :title="$t('Entfernen')" :aria-label="$t('Entfernen')" @click="deleteConsole(c)"><Trash2 class="h-4 w-4" /></button>
            </template>
          </div>
        </div>
        <p v-if="!consoles.length" class="text-sm text-gray-500">{{ $t('Keine Konsole hinterlegt.') }}</p>
      </section>

      <SnmpTargets :customer-id="customer.id" />
    </template>
  </div>
</template>
