<script setup>
import { formatDate } from '../utils/network'
import { onMounted, ref } from 'vue'
import { PlugZap, RefreshCw } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { t } from '../i18n'

const status = ref(null)
const message = ref('')
const error = ref('')

const labels = { customers: t('Kunden'), contracts: t('Verträge'), devices: t('Inventar') }
const fmt = (v) => formatDate(v)

async function load() {
  try {
    const { data } = await api.get('/api/v1/integrations/cybertools')
    status.value = data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function sync(full = false) {
  message.value = ''
  error.value = ''
  try {
    const { data } = await api.post('/api/v1/integrations/cybertools/sync', { full })
    message.value = data.message
    setTimeout(load, 3000)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <h1 class="flex items-center gap-2 text-2xl font-semibold"><PlugZap class="h-6 w-6 text-blue-500" /> {{ $t('Integrationen') }}</h1>

    <section v-if="status" class="card space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-lg font-semibold">{{ $t('Cybertools') }}</h2>
          <p class="text-sm text-gray-400">
            <template v-if="status.enabled">{{ $t('{url} · {customers} Kunden übernommen', { url: status.url, customers: status.customers }) }}</template>
            <template v-else>{{ $t('Nicht eingerichtet: CYBERTOOLS_URL und CYBERTOOLS_TOKEN in der .env setzen.') }}</template>
          </p>
        </div>
        <div v-if="status.enabled" class="flex gap-2">
          <button class="btn-primary" @click="sync(false)"><RefreshCw class="h-4 w-4" /> {{ $t('Jetzt abgleichen') }}</button>
          <button class="btn-secondary" @click="sync(true)">{{ $t('Vollständig') }}</button>
        </div>
      </div>
      <p v-if="message" class="text-sm text-green-400">{{ message }}</p>
      <p v-if="error" class="text-sm text-red-400">{{ error }}</p>
      <table class="w-full text-sm">
        <thead class="table-head"><tr><th class="py-2">{{ $t('Bereich') }}</th><th class="py-2">{{ $t('Letzter Erfolg') }}</th><th class="py-2">{{ $t('Stand (Cybertools-Zeit)') }}</th><th class="py-2">{{ $t('Letzter Lauf') }}</th><th class="py-2">{{ $t('Fehler') }}</th></tr></thead>
        <tbody>
          <tr v-for="r in status.resources" :key="r.resource" class="border-b border-gray-900">
            <td class="py-2">{{ labels[r.resource] || r.resource }}</td>
            <td class="py-2 text-gray-400">{{ fmt(r.last_success_at) }}</td>
            <td class="py-2 text-gray-400">{{ fmt(r.cursor) }}</td>
            <td class="py-2 text-gray-400">{{ r.stats ? Object.entries(r.stats).filter(([, v]) => v).map(([k, v]) => `${k} ${v}`).join(' · ') : '–' }}</td>
            <td class="py-2 text-red-400">{{ r.last_error || '' }}</td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>
