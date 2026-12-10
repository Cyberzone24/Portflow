<script setup>
import { computed, onMounted, ref } from 'vue'
import { Pencil, Plus, Trash2, Wifi } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import { SOURCE_LABELS, formatDate, label, useNetworkMeta } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const auth = useAuthStore()
const meta = useNetworkMeta()
const canEdit = computed(() => auth.can('network.write'))

const vlans = ref([])
const ranges = ref([])
const wlans = ref([])
const sites = ref([])
const error = ref('')
// Ein Formular zur Zeit: { kind: 'vlan' | 'range' | 'wlan', ...Felder }
const form = ref(null)

const siteName = (id) => sites.value.find((s) => s.id === id)?.name || '–'

async function load() {
  error.value = ''
  try {
    const base = `/api/v1/customers/${props.id}`
    const [v, r, w, c] = await Promise.all([api.get(`${base}/vlans`), api.get(`${base}/ip-ranges`), api.get(`${base}/wlans`), api.get(base)])
    vlans.value = v.data.data
    ranges.value = r.data.data
    wlans.value = w.data.data
    sites.value = c.data.data.sites || []
  } catch (e) {
    error.value = errorMessage(e)
  }
}

const EMPTY = {
  vlan: { vid: null, name: '', site_id: null, description: '', color: '' },
  range: { cidr: '', name: '', site_id: null, vlan_id: null, gateway: '', dns_servers: '', dns_zone: '', dhcp_start: '', dhcp_end: '' },
  wlan: { ssid: '', site_id: null, vlan_id: null, security: 'wpa_personal', protocol: 'wpa2', encryption: 'ccmp', is_guest: false, client_isolation: null, hidden: false, enabled: true, description: '' },
}
function create(kind) {
  form.value = { kind, ...EMPTY[kind], site_id: sites.value.length === 1 ? sites.value[0].id : null }
}
function edit(kind, row) {
  const values = Object.fromEntries(Object.keys(EMPTY[kind]).map((k) => [k, row[k] ?? EMPTY[kind][k]]))
  form.value = { kind, id: row.id, source: row.source, ...values }
}

const ENDPOINT = { vlan: ['vlans', 'vlans'], range: ['ip-ranges', 'ip-ranges'], wlan: ['wlans', 'wlans'] }
async function save() {
  const { kind, id, source, ...fields } = form.value
  // Leere Texte als null senden (Validierung: ip, Farbe …)
  const payload = Object.fromEntries(Object.entries(fields).map(([k, v]) => [k, v === '' ? null : v]))
  try {
    if (id) await api.patch(`/api/v1/${ENDPOINT[kind][1]}/${id}`, payload)
    else await api.post(`/api/v1/customers/${props.id}/${ENDPOINT[kind][0]}`, payload)
    form.value = null
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function remove(kind, row, text) {
  if (!confirm(t('{text} löschen?', { text }))) return
  try {
    await api.delete(`/api/v1/${ENDPOINT[kind][1]}/${row.id}`)
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(load)
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="space-y-6">
      <ErrorBox :message="error" />

      <form v-if="form" class="card grid gap-3 md:grid-cols-4" @submit.prevent="save">
        <h2 class="font-medium md:col-span-4">
          {{ { vlan: 'VLAN', range: $t('IP-Bereich'), wlan: 'WLAN' }[form.kind] }} {{ form.id ? $t('bearbeiten') : $t('anlegen') }}
          <span v-if="form.source === 'unifi'" class="ml-2 text-xs font-normal text-amber-400">{{ $t('aus UniFi – Änderungen überschreibt der nächste Abgleich') }}</span>
        </h2>
        <template v-if="form.kind === 'vlan'">
          <div><label class="label">{{ $t('VLAN-ID') }}</label><input v-model.number="form.vid" type="number" min="1" max="4094" class="input" required /></div>
          <div><label class="label">{{ $t('Name') }}</label><input v-model="form.name" class="input" required /></div>
          <div><label class="label">{{ $t('Farbe') }}</label><input v-model="form.color" class="input" placeholder="#22c55e" /></div>
        </template>
        <template v-else-if="form.kind === 'range'">
          <div><label class="label">{{ $t('Netz (CIDR)') }}</label><input v-model="form.cidr" class="input" placeholder="10.0.10.0/24" required /></div>
          <div><label class="label">{{ $t('Name') }}</label><input v-model="form.name" class="input" /></div>
          <div>
            <label class="label">{{ $t('VLAN') }}</label>
            <select v-model="form.vlan_id" class="input"><option :value="null">–</option><option v-for="v in vlans" :key="v.id" :value="v.id">{{ v.vid }} · {{ v.name }}</option></select>
          </div>
          <div><label class="label">{{ $t('Gateway') }}</label><input v-model="form.gateway" class="input" /></div>
          <div><label class="label">{{ $t('DNS-Server') }}</label><input v-model="form.dns_servers" class="input" /></div>
          <div><label class="label">{{ $t('DNS-Zone') }}</label><input v-model="form.dns_zone" class="input" /></div>
          <div><label class="label">{{ $t('DHCP von') }}</label><input v-model="form.dhcp_start" class="input" /></div>
          <div><label class="label">{{ $t('DHCP bis') }}</label><input v-model="form.dhcp_end" class="input" /></div>
        </template>
        <template v-else>
          <div><label class="label">{{ $t('SSID') }}</label><input v-model="form.ssid" class="input" maxlength="32" required /></div>
          <div>
            <label class="label">{{ $t('Absicherung') }}</label>
            <select v-model="form.security" class="input"><option v-for="(t, k) in meta?.wlan_security" :key="k" :value="k">{{ t }}</option></select>
          </div>
          <div v-if="form.security.startsWith('wpa')">
            <label class="label">{{ $t('Protokoll') }}</label>
            <select v-model="form.protocol" class="input"><option v-for="(t, k) in meta?.wlan_protocols" :key="k" :value="k">{{ t }}</option></select>
          </div>
          <div v-if="form.security.startsWith('wpa')">
            <label class="label">{{ $t('Verschlüsselung') }}</label>
            <select v-model="form.encryption" class="input"><option value="ccmp">{{ $t('AES (CCMP)') }}</option><option value="tkip">{{ $t('TKIP') }}</option><option value="auto">{{ $t('Auto (AES + TKIP)') }}</option></select>
          </div>
          <div>
            <label class="label">{{ $t('VLAN') }}</label>
            <select v-model="form.vlan_id" class="input"><option :value="null">{{ $t('– Standard –') }}</option><option v-for="v in vlans" :key="v.id" :value="v.id">{{ v.vid }} · {{ v.name }}</option></select>
          </div>
          <div class="flex flex-wrap items-end gap-4 pb-2 text-sm text-gray-300 md:col-span-3">
            <label class="flex items-center gap-2"><input v-model="form.is_guest" type="checkbox" /> {{ $t('Gast-WLAN') }}</label>
            <label class="flex items-center gap-2"><input v-model="form.client_isolation" type="checkbox" /> {{ $t('Client-Isolation') }}</label>
            <label class="flex items-center gap-2"><input v-model="form.hidden" type="checkbox" /> {{ $t('versteckt') }}</label>
            <label class="flex items-center gap-2"><input v-model="form.enabled" type="checkbox" /> {{ $t('aktiv') }}</label>
          </div>
        </template>
        <div v-if="sites.length > 1">
          <label class="label">{{ $t('Standort') }}</label>
          <select v-model="form.site_id" class="input"><option :value="null">{{ $t('– alle –') }}</option><option v-for="s in sites" :key="s.id" :value="s.id">{{ s.name }}</option></select>
        </div>
        <textarea v-if="form.kind !== 'range'" v-model="form.description" class="input md:col-span-4" rows="2" :placeholder="$t('Beschreibung')" />
        <div class="flex justify-end gap-2 md:col-span-4">
          <button type="button" class="btn-secondary" @click="form = null">{{ $t('Abbrechen') }}</button>
          <button class="btn-primary">{{ $t('Speichern') }}</button>
        </div>
      </form>

      <section class="space-y-2">
        <div class="flex items-center justify-between">
          <h2 class="text-lg font-medium">{{ $t('VLANs') }}</h2>
          <button v-if="canEdit" class="btn-secondary" @click="create('vlan')"><Plus class="h-4 w-4" /> {{ $t('VLAN') }}</button>
        </div>
        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('ID') }}</th><th class="px-4 py-2">{{ $t('Name') }}</th><th class="px-4 py-2">{{ $t('Netze') }}</th><th class="px-4 py-2">{{ $t('Standort') }}</th><th class="px-4 py-2">{{ $t('Quelle') }}</th><th /></tr></thead>
            <tbody class="divide-y divide-gray-800">
              <tr v-for="v in vlans" :key="v.id">
                <td class="px-4 py-2 font-mono"><span v-if="v.color" class="mr-2 inline-block h-2.5 w-2.5 rounded-full" :style="{ background: v.color }" />{{ v.vid }}</td>
                <td class="px-4 py-2">{{ v.name }}<div v-if="v.description" class="text-xs text-gray-500">{{ v.description }}</div></td>
                <td class="px-4 py-2 font-mono text-xs text-gray-400">{{ v.ip_ranges.map((r) => r.cidr).join(', ') || '–' }}</td>
                <td class="px-4 py-2 text-gray-400">{{ siteName(v.site_id) }}</td>
                <td class="px-4 py-2 text-gray-400">{{ label(SOURCE_LABELS, v.source) }}</td>
                <td class="whitespace-nowrap px-2 py-1 text-right">
                  <template v-if="canEdit">
                    <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-amber-400" :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')" @click="edit('vlan', v)"><Pencil class="h-4 w-4" /></button>
                    <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-red-400" :title="$t('Löschen')" :aria-label="$t('Löschen')" @click="remove('vlan', v, `VLAN ${v.vid}`)"><Trash2 class="h-4 w-4" /></button>
                  </template>
                </td>
              </tr>
              <tr v-if="!vlans.length"><td colspan="6" class="px-4 py-3 text-gray-500">{{ $t('Keine VLANs.') }}</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="space-y-2">
        <div class="flex items-center justify-between">
          <h2 class="text-lg font-medium">{{ $t('IP-Bereiche') }}</h2>
          <button v-if="canEdit" class="btn-secondary" @click="create('range')"><Plus class="h-4 w-4" /> {{ $t('IP-Bereich') }}</button>
        </div>
        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('Netz') }}</th><th class="px-4 py-2">{{ $t('Name') }}</th><th class="px-4 py-2">{{ $t('VLAN') }}</th><th class="px-4 py-2">{{ $t('Gateway') }}</th><th class="px-4 py-2">{{ $t('DHCP') }}</th><th class="px-4 py-2">{{ $t('DNS') }}</th><th /></tr></thead>
            <tbody class="divide-y divide-gray-800">
              <tr v-for="r in ranges" :key="r.id">
                <td class="px-4 py-2 font-mono">{{ r.cidr }}</td>
                <td class="px-4 py-2">{{ r.name || '–' }}</td>
                <td class="px-4 py-2 text-gray-400">{{ r.vlan ? `${r.vlan.vid} · ${r.vlan.name}` : '–' }}</td>
                <td class="px-4 py-2 font-mono text-gray-400">{{ r.gateway || '–' }}</td>
                <td class="px-4 py-2 font-mono text-xs text-gray-400">{{ r.dhcp_start ? `${r.dhcp_start} – ${r.dhcp_end}` : '–' }}</td>
                <td class="px-4 py-2 text-xs text-gray-400">{{ [r.dns_servers, r.dns_zone].filter(Boolean).join(' · ') || '–' }}</td>
                <td class="whitespace-nowrap px-2 py-1 text-right">
                  <template v-if="canEdit">
                    <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-amber-400" :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')" @click="edit('range', r)"><Pencil class="h-4 w-4" /></button>
                    <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-red-400" :title="$t('Löschen')" :aria-label="$t('Löschen')" @click="remove('range', r, r.cidr)"><Trash2 class="h-4 w-4" /></button>
                  </template>
                </td>
              </tr>
              <tr v-if="!ranges.length"><td colspan="7" class="px-4 py-3 text-gray-500">{{ $t('Keine IP-Bereiche.') }}</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="space-y-2">
        <div class="flex items-center justify-between">
          <h2 class="text-lg font-medium">{{ $t('WLANs') }}</h2>
          <button v-if="canEdit" class="btn-secondary" @click="create('wlan')"><Plus class="h-4 w-4" /> {{ $t('WLAN') }}</button>
        </div>
        <div class="card overflow-x-auto p-0">
          <table class="w-full text-sm">
            <thead class="table-head"><tr><th class="px-4 py-2">{{ $t('SSID') }}</th><th class="px-4 py-2">{{ $t('Absicherung') }}</th><th class="px-4 py-2">{{ $t('VLAN') }}</th><th class="px-4 py-2">{{ $t('Eigenschaften') }}</th><th class="px-4 py-2">{{ $t('Quelle') }}</th><th /></tr></thead>
            <tbody class="divide-y divide-gray-800">
              <tr v-for="w in wlans" :key="w.id" :class="!w.enabled && 'opacity-50'">
                <td class="px-4 py-2 font-medium"><Wifi class="mr-1 inline h-4 w-4 text-gray-500" />{{ w.ssid }}</td>
                <td class="px-4 py-2" :class="w.security === 'open' || w.security === 'wep' || w.encryption === 'tkip' || w.protocol === 'wpa1' ? 'text-red-400' : 'text-gray-300'">{{ w.security_label }}</td>
                <td class="px-4 py-2 text-gray-400">{{ w.vlan ? `${w.vlan.vid} · ${w.vlan.name}` : $t('Standard') }}</td>
                <td class="px-4 py-2 text-xs text-gray-400">
                  {{ [w.is_guest && $t('Gast'), w.is_guest && w.client_isolation === false && $t('ohne Isolation'), w.client_isolation && $t('Client-Isolation'), w.hidden && $t('versteckt'), !w.enabled && $t('deaktiviert'), w.band].filter(Boolean).join(' · ') || '–' }}
                </td>
                <td class="px-4 py-2 text-gray-400" :title="w.observed_at ? $t('zuletzt gesehen {date}', { date: formatDate(w.observed_at) }) : ''">{{ label(SOURCE_LABELS, w.source) }}</td>
                <td class="whitespace-nowrap px-2 py-1 text-right">
                  <template v-if="canEdit">
                    <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-amber-400" :title="$t('Bearbeiten')" :aria-label="$t('Bearbeiten')" @click="edit('wlan', w)"><Pencil class="h-4 w-4" /></button>
                    <button class="rounded p-1.5 text-gray-400 hover:bg-gray-800 hover:text-red-400" :title="$t('Löschen')" :aria-label="$t('Löschen')" @click="remove('wlan', w, $t('WLAN „{ssid}“', { ssid: w.ssid }))"><Trash2 class="h-4 w-4" /></button>
                  </template>
                </td>
              </tr>
              <tr v-if="!wlans.length"><td colspan="6" class="px-4 py-3 text-gray-500">{{ $t('Keine WLANs. Mit UniFi werden sie beim Abgleich übernommen.') }}</td></tr>
            </tbody>
          </table>
        </div>
      </section>
    </div>
  </div>
</template>
