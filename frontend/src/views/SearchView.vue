<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Search } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import ErrorBox from '../components/ErrorBox.vue'
import { t } from '../i18n'

const route = useRoute()
const router = useRouter()
const q = ref(route.query.q || '')
const results = ref([])
const error = ref('')
const searched = ref(false)

const KINDS = { device: t('Geräte'), port: t('Ports'), client: t('Clients (MAC/IP)'), connection: t('Kabel'), location: t('Orte') }
const grouped = computed(() => Object.entries(KINDS).map(([kind, title]) => ({ kind, title, items: results.value.filter((r) => r.kind === kind) })).filter((g) => g.items.length))

function target(r) {
  if (r.kind === 'device') return { name: 'device', params: { id: r.id } }
  if (r.kind === 'port') return { name: 'device', params: { id: r.device_id }, query: { port: r.id } }
  if (r.kind === 'client') return { name: 'device', params: { id: r.device_id }, query: { port: r.port_id } }
  if (r.kind === 'location') return { name: 'customer-devices', params: { id: r.customer.id }, query: { location_id: r.id } }
  return { name: 'customer', params: { id: r.customer.id } }
}

let timer
async function run() {
  router.replace({ query: q.value ? { q: q.value } : {} })
  if (q.value.trim().length < 2) {
    results.value = []
    searched.value = false
    return
  }
  try {
    results.value = (await api.get('/api/v1/search', { params: { q: q.value } })).data.data
    searched.value = true
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  }
}
watch(q, () => { clearTimeout(timer); timer = setTimeout(run, 250) })
watch(() => route.query.q, (v) => { if ((v || '') !== q.value) q.value = v || '' })
run()
</script>

<template>
  <div class="space-y-4">
    <h1 class="text-2xl font-semibold">{{ $t('Suche') }}</h1>
    <div class="relative">
      <Search class="absolute left-3 top-3 h-5 w-5 text-gray-500" />
      <input v-model="q" class="input py-2.5 pl-10 text-base" :placeholder="$t('Gerät, Port, MAC (beliebige Schreibweise), IP, Hostname, Kabel, Raum')" autofocus />
    </div>
    <ErrorBox :message="error" />
    <p v-if="searched && !results.length" class="text-sm text-gray-500">{{ $t('Nichts gefunden.') }}</p>
    <section v-for="g in grouped" :key="g.kind" class="space-y-1">
      <h2 class="label">{{ g.title }}</h2>
      <div class="card divide-y divide-gray-800 p-0">
        <RouterLink v-for="r in g.items" :key="r.kind + r.id" :to="target(r)" class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-2 hover:bg-gray-900/50">
          <div>
            <div class="font-medium">{{ r.title || '–' }}</div>
            <div class="text-xs text-gray-500">{{ r.subtitle }}</div>
          </div>
          <span class="text-xs text-gray-500">{{ r.customer?.name }}</span>
        </RouterLink>
      </div>
    </section>
  </div>
</template>
