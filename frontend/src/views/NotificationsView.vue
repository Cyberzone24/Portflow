<script setup>
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { Bell, CheckCheck, Settings } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { formatDate } from '../utils/network'
import ErrorBox from '../components/ErrorBox.vue'
import Pager from '../components/Pager.vue'
import { useNotificationStore } from '../stores/notifications'

const router = useRouter()
const store = useNotificationStore()
const items = ref([])
const meta = ref(null)
const page = ref(1)
const unreadOnly = ref(false)
const error = ref('')

const LEVEL = { minimal: 'border-red-500/60', progress: 'border-amber-500/60', all: 'border-gray-700' }

async function load() {
  try {
    const { data } = await api.get('/api/v1/me/notifications', { params: { page: page.value, unread: unreadOnly.value ? 1 : 0 } })
    items.value = data.data
    meta.value = data.meta
    store.unread = data.meta.unread
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function open(n) {
  if (!n.read_at) {
    const { data } = await api.post(`/api/v1/me/notifications/${n.id}/read`)
    store.unread = data.unread
    n.read_at = new Date().toISOString()
  }
  if (n.url) router.push(n.url)
}
async function readAll() {
  await api.post('/api/v1/me/notifications/read')
  store.unread = 0
  load()
}
onMounted(load)
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="flex items-center gap-2 text-2xl font-semibold"><Bell class="h-6 w-6 text-blue-500" /> {{ $t('Benachrichtigungen') }}</h1>
      <div class="flex items-center gap-2">
        <label class="flex items-center gap-2 text-sm text-gray-400"><input v-model="unreadOnly" type="checkbox" @change="page = 1; load()" /> {{ $t('nur ungelesene') }}</label>
        <button class="btn-secondary" :disabled="!store.unread" @click="readAll"><CheckCheck class="h-4 w-4" /> {{ $t('Alle gelesen') }}</button>
        <RouterLink :to="{ name: 'account' }" class="btn-secondary"><Settings class="h-4 w-4" /> {{ $t('Einstellungen') }}</RouterLink>
      </div>
    </div>
    <ErrorBox :message="error" />
    <button v-for="n in items" :key="n.id" class="card block w-full border-l-4 text-left hover:bg-gray-900/60" :class="[LEVEL[n.level], !n.read_at ? '' : 'opacity-60']" @click="open(n)">
      <div class="flex flex-wrap items-baseline justify-between gap-2">
        <span class="font-medium" :class="!n.read_at && 'text-white'">{{ n.title }}</span>
        <span class="text-xs text-gray-500">{{ n.customer ? `${n.customer} · ` : '' }}{{ formatDate(n.created_at) }}</span>
      </div>
      <div v-for="(l, i) in n.lines" :key="i" class="text-sm text-gray-400">{{ l }}</div>
    </button>
    <p v-if="meta && !items.length" class="text-sm text-gray-500">{{ $t('Keine Benachrichtigungen.') }}</p>
    <Pager :info="meta && { page: meta.current_page, last: meta.last_page, total: meta.total }" @page="(p) => { page = p; load() }" />
  </div>
</template>
