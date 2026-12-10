<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft } from '@lucide/vue'
import api from '../utils/api'
import { t } from '../i18n'

const props = defineProps({ customerId: { type: String, required: true } })
const customer = ref(null)
const route = useRoute()
const router = useRouter()
// Mobil: Bereichsauswahl statt langer Reiterleiste
const current = computed({
  get: () => route.name,
  set: (name) => router.push({ name, params: { id: props.customerId } }),
})

const tabs = [
  { name: 'customer', label: t('Übersicht') },
  { name: 'customer-stats', label: t('Statistik') },
  { name: 'customer-locations', label: t('Orte') },
  { name: 'customer-devices', label: t('Geräte') },
  { name: 'customer-portview', label: t('Portview') },
  { name: 'customer-topology', label: t('Topologie') },
  { name: 'customer-networks', label: t('Netze') },
  { name: 'customer-security', label: t('Sicherheit') },
  { name: 'customer-scans', label: t('Scans') },
  { name: 'customer-drift', label: t('Abweichungen') },
  { name: 'customer-automation', label: t('Automation') },
  { name: 'customer-reports', label: t('Berichte') },
  { name: 'customer-journal', label: t('Journal') },
  { name: 'customer-exchange', label: t('Import/Export') },
  { name: 'customer-record', label: t('Dose erfassen') },
]

// Kundenname je Kunde nur einmal laden
const cache = new Map()
async function load() {
  if (!cache.has(props.customerId)) cache.set(props.customerId, api.get(`/api/v1/customers/${props.customerId}`).then(({ data }) => data.data))
  customer.value = await cache.get(props.customerId).catch(() => null)
}
onMounted(load)
watch(() => props.customerId, load)
</script>

<template>
  <div class="mb-6 space-y-3">
    <RouterLink to="/customers" class="inline-flex items-center gap-1 text-sm text-gray-400 hover:text-white"><ArrowLeft class="h-4 w-4" /> {{ $t('Kunden') }}</RouterLink>
    <div v-if="customer" class="flex flex-wrap items-baseline gap-x-3">
      <h1 class="text-2xl font-semibold">{{ customer.name }}</h1>
      <span class="text-sm text-gray-500">{{ customer.customer_number }}</span>
    </div>
    <select v-model="current" class="input md:hidden" :aria-label="$t('Bereich')">
      <option v-for="t in tabs" :key="t.name" :value="t.name">{{ t.label }}</option>
    </select>
    <nav class="-mx-1 hidden gap-1 overflow-x-auto border-b border-gray-800 pb-px md:flex">
      <RouterLink
        v-for="t in tabs"
        :key="t.name"
        :to="{ name: t.name, params: { id: customerId } }"
        class="whitespace-nowrap rounded-t-lg px-3 py-2 text-sm text-gray-400 hover:text-white"
        exact-active-class="border-b-2 border-blue-500 text-white"
      >
        {{ t.label }}
      </RouterLink>
    </nav>
  </div>
</template>
