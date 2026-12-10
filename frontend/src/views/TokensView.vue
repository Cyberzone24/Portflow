<script setup>
import { formatDate } from '../utils/network'
import { onMounted, ref } from 'vue'
import { Copy, KeyRound, Plus, Trash2 } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { t } from '../i18n'

const tokens = ref([])
const form = ref({ name: '', abilities: ['read'], expires_in_days: 365 })
const created = ref('')
const error = ref('')

async function load() {
  const { data } = await api.get('/api/v1/tokens')
  tokens.value = data.data
}
async function create() {
  error.value = ''
  try {
    const { data } = await api.post('/api/v1/tokens', form.value)
    created.value = data.token
    form.value = { name: '', abilities: ['read'], expires_in_days: 365 }
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function revoke(item) {
  if (!confirm(t('Token „{name}“ widerrufen?', { name: item.name }))) return
  await api.delete(`/api/v1/tokens/${item.id}`)
  load()
}
const copy = () => navigator.clipboard?.writeText(created.value)
const fmt = (v) => formatDate(v)

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <h1 class="flex items-center gap-2 text-2xl font-semibold"><KeyRound class="h-6 w-6 text-blue-500" /> {{ $t('API-Tokens') }}</h1>
    <p class="text-sm text-gray-400">{{ $t('Für das Portflow-CLI und andere Programme. Ein Token hat höchstens die Rechte deines Kontos. Alle Endpunkte stehen in der') }} <RouterLink to="/settings/api" class="text-blue-400 hover:underline">{{ $t('API-Dokumentation') }}</RouterLink>.</p>

    <form class="card grid gap-3 md:grid-cols-4" @submit.prevent="create">
      <input v-model="form.name" class="input md:col-span-2" :placeholder="$t('Name, z. B. CLI Laptop')" required />
      <div class="flex items-center gap-4 text-sm text-gray-300">
        <label class="flex items-center gap-2"><input v-model="form.abilities" type="checkbox" value="read" /> {{ $t('Lesen') }}</label>
        <label class="flex items-center gap-2"><input v-model="form.abilities" type="checkbox" value="write" /> {{ $t('Schreiben') }}</label>
      </div>
      <button class="btn-primary justify-center"><Plus class="h-4 w-4" /> {{ $t('Token erstellen') }}</button>
    </form>
    <p v-if="error" class="text-sm text-red-400">{{ error }}</p>

    <div v-if="created" class="card border-green-900">
      <p class="mb-2 text-sm text-green-400">{{ $t('Token jetzt kopieren – er wird nur einmal angezeigt.') }}</p>
      <div class="flex gap-2">
        <code class="flex-1 overflow-x-auto rounded bg-gray-900 px-3 py-2 text-sm">{{ created }}</code>
        <button class="btn-secondary" :title="$t('Kopieren')" :aria-label="$t('Kopieren')" @click="copy"><Copy class="h-4 w-4" /></button>
      </div>
    </div>

    <div class="card overflow-x-auto p-0">
      <table class="w-full text-sm">
        <thead class="table-head"><tr><th class="px-4 py-3">{{ $t('Name') }}</th><th class="px-4 py-3">{{ $t('Rechte') }}</th><th class="px-4 py-3">{{ $t('Zuletzt genutzt') }}</th><th class="px-4 py-3">{{ $t('Läuft ab') }}</th><th></th></tr></thead>
        <tbody>
          <tr v-for="t in tokens" :key="t.id" class="border-b border-gray-900">
            <td class="px-4 py-3">{{ t.name }}</td>
            <td class="px-4 py-3 text-gray-400">{{ t.abilities.join(', ') }}</td>
            <td class="px-4 py-3 text-gray-400">{{ fmt(t.last_used_at) }}</td>
            <td class="px-4 py-3 text-gray-400">{{ fmt(t.expires_at) }}</td>
            <td class="px-4 py-3 text-right"><button class="rounded p-1.5 text-gray-400 hover:text-red-400" :title="$t('Widerrufen')" :aria-label="$t('Widerrufen')" @click="revoke(t)"><Trash2 class="h-4 w-4" /></button></td>
          </tr>
          <tr v-if="!tokens.length"><td colspan="5" class="px-4 py-6 text-center text-gray-500">{{ $t('Keine Tokens.') }}</td></tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
