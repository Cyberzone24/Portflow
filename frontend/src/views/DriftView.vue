<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Check, X } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import { DRIFT_LABELS, formatDate, pageInfo } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

const items = ref([])
const summary = ref({})
const info = ref(null)
const error = ref('')
const notice = ref('')
const filter = reactive({ class: route.query.class || '', severity: route.query.severity || '', device_id: route.query.device_id || '', page: 1 })
const canEdit = computed(() => auth.can('network.write'))

async function load() {
  error.value = ''
  const query = { class: filter.class || undefined, severity: filter.severity || undefined, device_id: filter.device_id || undefined }
  router.replace({ query })
  try {
    const { data } = await api.get(`/api/v1/customers/${props.id}/drift`, { params: { ...query, page: filter.page, per_page: 100 } })
    items.value = data.data
    summary.value = data.summary || {}
    info.value = pageInfo(data)
  } catch (e) {
    error.value = errorMessage(e)
  }
}
watch(() => [filter.class, filter.severity, filter.device_id], () => { filter.page = 1; load() })

async function accept(item) {
  try {
    const { data } = await api.post(`/api/v1/ports/${item.port.id}/drift/accept`, { class: item.class })
    notice.value = `${item.device.name} · ${item.port.name}: ${data.message}`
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
    <div class="space-y-4">
      <ErrorBox :message="error" />
      <p v-if="notice" class="text-sm text-green-400">{{ notice }}</p>
      <p class="text-sm text-gray-400">{{ $t('Unterschiede zwischen Dokumentation (Soll) und Beobachtung (Ist, aus UniFi, SNMP oder CLI).') }}</p>

      <div class="flex flex-wrap gap-2">
        <button
          v-for="(count, cls) in summary"
          :key="cls"
          class="rounded-full border px-3 py-1 text-xs"
          :class="filter.class === cls ? 'border-blue-500 bg-blue-950 text-white' : 'border-gray-800 text-gray-400 hover:text-white'"
          @click="filter.class = filter.class === cls ? '' : cls"
        >
          {{ DRIFT_LABELS[cls] || cls }} · {{ count }}
        </button>
        <span v-if="!Object.keys(summary).length" class="text-sm text-green-400">{{ $t('Keine Abweichungen.') }}</span>
        <button v-if="filter.device_id" class="flex items-center gap-1 rounded-full border border-blue-500 px-3 py-1 text-xs text-white" @click="filter.device_id = ''">
          {{ $t('nur ein Gerät') }} <X class="h-3 w-3" />
        </button>
        <select v-model="filter.severity" class="input ml-auto w-auto">
          <option value="">{{ $t('Alle Stufen') }}</option><option value="warn">{{ $t('Warnungen') }}</option><option value="info">{{ $t('Hinweise') }}</option>
        </select>
      </div>

      <div class="card overflow-x-auto p-0">
        <table class="w-full text-sm">
          <thead class="table-head">
            <tr><th class="px-3 py-2">{{ $t('Gerät · Port') }}</th><th class="px-3 py-2">{{ $t('Abweichung') }}</th><th class="px-3 py-2">{{ $t('Soll') }}</th><th class="px-3 py-2">{{ $t('Ist') }}</th><th class="px-3 py-2">{{ $t('Beobachtet') }}</th><th class="px-3 py-2"></th></tr>
          </thead>
          <tbody class="divide-y divide-gray-800">
            <tr v-for="(item, i) in items" :key="i">
              <td class="px-3 py-2">
                <RouterLink :to="{ name: 'device', params: { id: item.device.id }, query: { port: item.port.id } }" class="hover:text-blue-400">{{ item.device.name }} · {{ item.port.name }}</RouterLink>
                <div class="text-xs text-gray-500">{{ item.device.location }}</div>
              </td>
              <td class="px-3 py-2">
                <span :class="item.severity === 'warn' ? 'text-amber-400' : 'text-gray-400'">{{ DRIFT_LABELS[item.class] || item.class }}</span>
                <div v-if="item.details && typeof item.details === 'string'" class="text-xs text-gray-500">{{ item.details }}</div>
              </td>
              <td class="px-3 py-2 text-gray-400">{{ item.expected ?? '–' }}</td>
              <td class="px-3 py-2">{{ item.current ?? '–' }}</td>
              <td class="whitespace-nowrap px-3 py-2 text-gray-500">{{ formatDate(item.observed_at) }}</td>
              <td class="px-3 py-2 text-right">
                <button v-if="canEdit && item.acceptable" class="btn-secondary whitespace-nowrap py-1" :title="$t('Ist-Wert in die Dokumentation übernehmen')" @click="accept(item)">
                  <Check class="h-4 w-4" /> {{ $t('Soll übernehmen') }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <Pager :info="info" @page="(p) => { filter.page = p; load() }" />
    </div>
  </div>
</template>
