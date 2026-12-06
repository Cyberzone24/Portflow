<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Building2, KeyRound, LogOut, PlugZap, Network, Search } from '@lucide/vue'
import { useAuthStore } from './stores/auth'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const showShell = computed(() => auth.user && !route.meta.guest)

const nav = computed(() =>
  [
    { to: '/search', label: 'Suche', icon: Search },
    { to: '/customers', label: 'Kunden', icon: Building2 },
    { to: '/settings/tokens', label: 'API-Tokens', icon: KeyRound },
    { to: '/settings/integrations', label: 'Integrationen', icon: PlugZap, permission: 'integrations.manage' },
  ].filter((item) => !item.permission || auth.can(item.permission)),
)

async function logout() {
  await auth.logout()
  router.push('/login')
}
</script>

<template>
  <div v-if="showShell" class="flex min-h-screen">
    <aside class="hidden w-60 shrink-0 flex-col border-r border-gray-800 bg-gray-950 md:flex">
      <div class="flex items-center gap-2 px-5 py-5 text-lg font-semibold">
        <Network class="h-5 w-5 text-blue-500" /> Portflow
      </div>
      <nav class="flex-1 space-y-1 px-3">
        <RouterLink
          v-for="item in nav"
          :key="item.to"
          :to="item.to"
          class="flex items-center gap-3 rounded-lg px-3 py-2 text-sm text-gray-400 hover:bg-gray-900 hover:text-white"
          active-class="bg-gray-900 text-white"
        >
          <component :is="item.icon" class="h-4 w-4" /> {{ item.label }}
        </RouterLink>
      </nav>
      <div class="border-t border-gray-800 px-5 py-4 text-sm">
        <div class="text-white">{{ auth.user.name }}</div>
        <div class="text-xs text-gray-500">{{ auth.user.roles?.join(', ') }}</div>
        <button class="mt-3 flex items-center gap-2 text-gray-400 hover:text-white" @click="logout">
          <LogOut class="h-4 w-4" /> Abmelden
        </button>
      </div>
    </aside>
    <div class="flex-1">
      <header class="flex items-center justify-between border-b border-gray-800 px-4 py-3 md:hidden">
        <span class="flex items-center gap-2 font-semibold"><Network class="h-5 w-5 text-blue-500" /> Portflow</span>
        <div class="flex gap-3 text-sm">
          <RouterLink v-for="item in nav" :key="item.to" :to="item.to" class="text-gray-400"><component :is="item.icon" class="h-5 w-5" /></RouterLink>
          <button @click="logout"><LogOut class="h-5 w-5 text-gray-400" /></button>
        </div>
      </header>
      <main class="mx-auto max-w-6xl p-4 md:p-8"><RouterView /></main>
    </div>
  </div>
  <RouterView v-else />
</template>
