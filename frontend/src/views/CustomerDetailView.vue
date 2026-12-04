<script setup>
import { computed, onMounted, ref } from 'vue'
import { ArrowLeft, ExternalLink, MapPin, Pencil, Plus, Router, Star, Trash2, Wifi } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import FeatureBadges from '../components/FeatureBadges.vue'

const props = defineProps({ id: { type: String, required: true } })
const auth = useAuthStore()

const customer = ref(null)
const consoles = ref([])
const error = ref('')
const siteForm = ref(null) // { id?, name, street, zip_code, city, country, notes, is_primary }
const consoleForm = ref(null)
const testResults = ref({})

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
  if (!confirm(`Standort „${site.name}“ löschen?`)) return
  try {
    await api.delete(`/api/v1/sites/${site.id}`)
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function newConsole() {
  consoleForm.value = { name: '', mode: 'cloud', console_id: '', base_url: '', api_key: '', verify_tls: true }
}
async function saveConsole() {
  try {
    await api.post(`/api/v1/customers/${customer.value.id}/unifi-consoles`, consoleForm.value)
    consoleForm.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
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
  if (!confirm(`Konsole „${c.name}“ entfernen?`)) return
  await api.delete(`/api/v1/unifi-consoles/${c.id}`)
  load()
}

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <RouterLink to="/customers" class="inline-flex items-center gap-1 text-sm text-gray-400 hover:text-white"><ArrowLeft class="h-4 w-4" /> Kunden</RouterLink>
    <p v-if="error" class="rounded-lg border border-red-900 bg-red-950/50 px-3 py-2 text-sm text-red-300">{{ error }}</p>

    <template v-if="customer">
      <div class="card flex flex-wrap items-start justify-between gap-4">
        <div>
          <div class="text-sm text-gray-500">{{ customer.customer_number || 'ohne Nummer' }}</div>
          <h1 class="text-2xl font-semibold">{{ customer.name }}</h1>
          <div class="mt-1 text-sm text-gray-400">
            {{ [customer.address.street, [customer.address.zip_code, customer.address.city].filter(Boolean).join(' ')].filter(Boolean).join(', ') || 'Keine Anschrift' }}
          </div>
          <div v-if="customer.features.length" class="mt-3"><FeatureBadges :features="customer.features" /></div>
        </div>
        <div class="flex flex-col items-end gap-2 text-sm">
          <span v-if="customer.archived_at" class="rounded bg-gray-800 px-2 py-1 text-gray-400">archiviert</span>
          <a v-if="customer.cybertools?.url" :href="customer.cybertools.url" target="_blank" rel="noopener" class="btn-secondary">
            <ExternalLink class="h-4 w-4" /> In Cybertools öffnen
          </a>
          <span class="text-xs text-gray-500">Quelle: {{ customer.source === 'cybertools' ? 'Cybertools' : 'lokal' }}</span>
        </div>
      </div>

      <section class="space-y-3">
        <div class="flex items-center justify-between">
          <h2 class="flex items-center gap-2 text-lg font-semibold"><MapPin class="h-5 w-5 text-blue-500" /> Standorte</h2>
          <button v-if="canManageSites" class="btn-secondary" @click="newSite"><Plus class="h-4 w-4" /> Standort</button>
        </div>

        <form v-if="siteForm" class="card grid gap-3 md:grid-cols-3" @submit.prevent="saveSite">
          <input v-model="siteForm.name" class="input" placeholder="Name, z. B. Hauptgebäude" required />
          <input v-model="siteForm.street" class="input" placeholder="Straße" />
          <div class="flex gap-2"><input v-model="siteForm.zip_code" class="input w-28" placeholder="PLZ" /><input v-model="siteForm.city" class="input" placeholder="Ort" /></div>
          <textarea v-model="siteForm.notes" class="input md:col-span-2" rows="2" placeholder="Hinweise (Zugang, Ansprechpartner vor Ort …)" />
          <div class="flex items-center justify-between gap-2">
            <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="siteForm.is_primary" type="checkbox" /> Hauptstandort</label>
            <div class="flex gap-2"><button type="button" class="btn-secondary" @click="siteForm = null">Abbrechen</button><button class="btn-primary">Speichern</button></div>
          </div>
        </form>

        <div class="grid gap-3 md:grid-cols-2">
          <div v-for="site in customer.sites" :key="site.id" class="card">
            <div class="flex items-start justify-between gap-2">
              <div>
                <div class="flex items-center gap-2 font-medium">
                  {{ site.name }} <Star v-if="site.is_primary" class="h-4 w-4 text-amber-500" title="Hauptstandort" />
                </div>
                <div class="text-sm text-gray-400">{{ [site.street, [site.zip_code, site.city].filter(Boolean).join(' ')].filter(Boolean).join(', ') || '–' }}</div>
                <div v-if="site.source === 'customer_address'" class="mt-1 text-xs text-gray-500">{{ customer.source === 'cybertools' ? 'Anschrift aus Cybertools' : 'Anschrift des Kunden' }}</div>
                <p v-if="site.notes" class="mt-2 whitespace-pre-line text-sm text-gray-400">{{ site.notes }}</p>
              </div>
              <div v-if="canManageSites" class="flex gap-1">
                <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-amber-400" title="Bearbeiten" @click="editSite(site)"><Pencil class="h-4 w-4" /></button>
                <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-red-400" title="Löschen" @click="deleteSite(site)"><Trash2 class="h-4 w-4" /></button>
              </div>
            </div>
          </div>
          <p v-if="!customer.sites.length" class="text-sm text-gray-500">Noch keine Standorte.</p>
        </div>
      </section>

      <section class="space-y-3">
        <div class="flex items-center justify-between">
          <h2 class="flex items-center gap-2 text-lg font-semibold"><Wifi class="h-5 w-5 text-blue-500" /> UniFi-Konsolen</h2>
          <button v-if="canManageIntegrations" class="btn-secondary" @click="newConsole"><Plus class="h-4 w-4" /> Konsole</button>
        </div>

        <form v-if="consoleForm" class="card grid gap-3 md:grid-cols-2" @submit.prevent="saveConsole">
          <input v-model="consoleForm.name" class="input" placeholder="Name, z. B. UDM Pro Büro" required />
          <select v-model="consoleForm.mode" class="input">
            <option value="cloud">Cloud Connector (api.ui.com, keine Portfreigabe)</option>
            <option value="local">Lokal (direkte Adresse)</option>
          </select>
          <input v-if="consoleForm.mode === 'cloud'" v-model="consoleForm.console_id" class="input" placeholder="Konsolen-ID aus dem Site Manager" required />
          <input v-else v-model="consoleForm.base_url" class="input" placeholder="https://192.168.1.1" required />
          <input v-model="consoleForm.api_key" type="password" class="input" autocomplete="off" :placeholder="consoleForm.mode === 'cloud' ? 'Site-Manager-API-Key' : 'API-Key (Network → Integrations)'" required />
          <label v-if="consoleForm.mode === 'local'" class="flex items-center gap-2 text-sm text-gray-400"><input v-model="consoleForm.verify_tls" type="checkbox" /> TLS-Zertifikat prüfen</label>
          <div class="flex justify-end gap-2 md:col-span-2"><button type="button" class="btn-secondary" @click="consoleForm = null">Abbrechen</button><button class="btn-primary">Speichern</button></div>
        </form>

        <div v-for="c in consoles" :key="c.id" class="card flex flex-wrap items-center justify-between gap-3">
          <div>
            <div class="flex items-center gap-2 font-medium"><Router class="h-4 w-4 text-gray-400" /> {{ c.name }}</div>
            <div class="text-sm text-gray-400">{{ c.mode === 'cloud' ? `Cloud Connector · ${c.console_id}` : c.base_url }}</div>
            <div v-if="testResults[c.id] && !testResults[c.id].busy" class="mt-1 text-sm" :class="testResults[c.id].ok ? 'text-green-400' : 'text-red-400'">
              {{ testResults[c.id].ok ? `Verbunden · Network ${testResults[c.id].application_version} · ${testResults[c.id].sites} Site(s)` : testResults[c.id].error }}
            </div>
          </div>
          <div v-if="canManageIntegrations" class="flex gap-2">
            <button class="btn-secondary" :disabled="testResults[c.id]?.busy" @click="testConsole(c)">Verbindung testen</button>
            <button class="btn-secondary" @click="deleteConsole(c)"><Trash2 class="h-4 w-4" /></button>
          </div>
        </div>
        <p v-if="!consoles.length" class="text-sm text-gray-500">Keine Konsole hinterlegt.</p>
      </section>
    </template>
  </div>
</template>
