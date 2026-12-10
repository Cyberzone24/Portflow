<script setup>
import { onMounted, ref, watch } from 'vue'
import { Building2, Plus, Search } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import FeatureBadges from '../components/FeatureBadges.vue'
import { useAuthStore } from '../stores/auth'
import ColumnPicker from '../components/ColumnPicker.vue'
import { useColumns } from '../utils/columns'
import { t } from '../i18n'

const auth = useAuthStore()
const columns = useColumns('customers', [
  { key: 'number', label: t('Nr.') },
  { key: 'name', label: t('Name'), fixed: true },
  { key: 'city', label: t('Ort') },
  { key: 'street', label: t('Straße'), default: false },
  { key: 'sites', label: t('Standorte') },
  { key: 'features', label: t('Leistungen') },
  { key: 'source', label: t('Quelle') },
])

const customers = ref([])
const meta = ref(null)
const search = ref('')
const includeArchived = ref(false)
const page = ref(1)
const loading = ref(false)
const error = ref('')
const showCreate = ref(false)
const form = ref({ name: '', customer_number: '', street: '', zip_code: '', city: '', country: 'DE' })

let timer
async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await api.get('/api/v1/customers', {
      params: { search: search.value || undefined, include_archived: includeArchived.value ? 1 : undefined, page: page.value },
    })
    customers.value = data.data
    meta.value = data.meta
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

async function create() {
  try {
    await api.post('/api/v1/customers', form.value)
    showCreate.value = false
    form.value = { name: '', customer_number: '', street: '', zip_code: '', city: '', country: 'DE' }
    load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

watch(search, () => {
  clearTimeout(timer)
  timer = setTimeout(() => { page.value = 1; load() }, 250)
})
watch([includeArchived, page], load)
onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="flex items-center gap-2 text-2xl font-semibold"><Building2 class="h-6 w-6 text-blue-500" /> {{ $t('Kunden') }}</h1>
      <button v-if="auth.user?.can_create_customers" class="btn-secondary" @click="showCreate = !showCreate"><Plus class="h-4 w-4" /> {{ $t('Lokaler Kunde') }}</button>
    </div>

    <form v-if="showCreate" class="card grid gap-3 md:grid-cols-3" @submit.prevent="create">
      <p class="text-sm text-gray-400 md:col-span-3">{{ $t('Nur ohne Cybertools-Anbindung möglich. Mit Anbindung kommen Kunden aus Cybertools.') }}</p>
      <input v-model="form.name" class="input" :placeholder="$t('Name')" required />
      <input v-model="form.customer_number" class="input" :placeholder="$t('Kundennummer')" />
      <input v-model="form.street" class="input" :placeholder="$t('Straße')" />
      <input v-model="form.zip_code" class="input" :placeholder="$t('PLZ')" />
      <input v-model="form.city" class="input" :placeholder="$t('Ort')" />
      <button class="btn-primary justify-center">{{ $t('Anlegen') }}</button>
    </form>

    <div class="flex flex-wrap items-center gap-3">
      <div class="relative flex-1">
        <Search class="absolute left-3 top-2.5 h-4 w-4 text-gray-500" />
        <input v-model="search" class="input pl-9" :placeholder="$t('Name, Kundennummer oder Ort')" />
      </div>
      <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="includeArchived" type="checkbox" /> {{ $t('Archivierte') }}</label>
      <div class="hidden md:block"><ColumnPicker :columns="columns" /></div>
    </div>

    <p v-if="error" class="text-sm text-red-400">{{ error }}</p>

    <!-- Mobil: Karten statt Tabelle -->
    <div class="space-y-2 md:hidden">
      <RouterLink v-for="c in customers" :key="c.id" :to="`/customers/${c.id}`" class="card block p-3 active:bg-gray-900">
        <div class="flex items-baseline justify-between gap-2">
          <span class="font-medium text-white">{{ c.name }}</span>
          <span class="shrink-0 text-xs text-gray-500">{{ c.customer_number }}</span>
        </div>
        <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-gray-400">
          <span v-if="c.address.city">{{ c.address.city }}</span>
          <span>{{ $t('{sites_count} Standorte', { sites_count: c.sites_count }) }}</span>
          <span v-if="c.archived_at" class="rounded bg-gray-800 px-1.5 py-0.5">{{ $t('archiviert') }}</span>
          <span v-else-if="!c.is_active" class="rounded bg-amber-900/40 px-1.5 py-0.5 text-amber-400">{{ $t('inaktiv') }}</span>
        </div>
      </RouterLink>
      <p v-if="!loading && customers.length === 0" class="py-6 text-center text-sm text-gray-500">{{ $t('Keine Kunden gefunden.') }}</p>
    </div>

    <div class="card hidden overflow-x-auto p-0 md:block">
      <table class="w-full text-sm">
        <thead class="table-head">
          <tr><th v-for="c in columns.defs.filter((c) => columns.show(c.key))" :key="c.key" class="px-4 py-3">{{ c.label }}</th></tr>
        </thead>
        <tbody>
          <tr v-for="c in customers" :key="c.id" class="border-b border-gray-900 hover:bg-gray-900/60">
            <td v-if="columns.show('number')" class="px-4 py-3 text-gray-400">{{ c.customer_number || '–' }}</td>
            <td class="px-4 py-3">
              <RouterLink :to="`/customers/${c.id}`" class="font-medium text-white hover:text-blue-400">{{ c.name }}</RouterLink>
              <span v-if="c.archived_at" class="ml-2 rounded bg-gray-800 px-1.5 py-0.5 text-xs text-gray-400">{{ $t('archiviert') }}</span>
              <span v-else-if="!c.is_active" class="ml-2 rounded bg-amber-900/40 px-1.5 py-0.5 text-xs text-amber-400">{{ $t('inaktiv') }}</span>
            </td>
            <td v-if="columns.show('city')" class="px-4 py-3 text-gray-400">{{ c.address.city || '–' }}</td>
            <td v-if="columns.show('street')" class="px-4 py-3 text-gray-400">{{ c.address.street || '–' }}</td>
            <td v-if="columns.show('sites')" class="px-4 py-3 text-gray-400">{{ c.sites_count }}</td>
            <td v-if="columns.show('features')" class="px-4 py-3"><FeatureBadges :features="c.features" /></td>
            <td v-if="columns.show('source')" class="px-4 py-3 text-gray-500">{{ c.source === 'cybertools' ? 'Cybertools' : $t('lokal') }}</td>
          </tr>
          <tr v-if="!loading && customers.length === 0"><td :colspan="columns.count.value" class="px-4 py-8 text-center text-gray-500">{{ $t('Keine Kunden gefunden.') }}</td></tr>
        </tbody>
      </table>
    </div>

    <div v-if="meta && meta.last_page > 1" class="flex items-center justify-end gap-2 text-sm">
      <button class="btn-secondary" :disabled="page <= 1" @click="page--">{{ $t('Zurück') }}</button>
      <span class="text-gray-400">{{ $t('Seite {current_page} von {last_page}', { current_page: meta.current_page, last_page: meta.last_page }) }}</span>
      <button class="btn-secondary" :disabled="page >= meta.last_page" @click="page++">{{ $t('Weiter') }}</button>
    </div>
  </div>
</template>
