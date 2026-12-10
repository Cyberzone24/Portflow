<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Bell, BookOpen, Building2, Copy, KeyRound, ListPlus, LogOut, Menu, PlugZap, Network, Search, UserRound, Users, X } from '@lucide/vue'
import { useAuthStore } from './stores/auth'
import { useNotificationStore } from './stores/notifications'
import { t } from './i18n'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const showShell = computed(() => auth.user && !route.meta.guest)
const notifications = useNotificationStore()
watch(showShell, (on) => (on ? notifications.start() : notifications.stop()), { immediate: true })

const nav = computed(() =>
  [
    { to: '/search', label: t('Suche'), icon: Search },
    { to: '/customers', label: t('Kunden'), icon: Building2 },
    { to: '/notifications', label: t('Benachrichtigungen'), icon: Bell, badge: true },
    { to: '/settings/account', label: t('Konto'), icon: UserRound },
    { to: '/settings/tokens', label: t('API-Tokens'), icon: KeyRound },
    { to: '/settings/api', label: t('API-Doku'), icon: BookOpen },
    { to: '/settings/templates', label: t('Gerätevorlagen'), icon: Copy },
    { to: '/settings/fields', label: t('Eigene Felder'), icon: ListPlus },
    { to: '/settings/integrations', label: t('Integrationen'), icon: PlugZap, permission: 'integrations.manage' },
    { to: '/settings/users', label: t('Benutzer'), icon: Users, permission: 'users.manage' },
  ].filter((item) => !item.permission || auth.can(item.permission)),
)

// Mobil: Navigation als ausklappbares Menü, schließt beim Seitenwechsel
const menuOpen = ref(false)
watch(() => route.fullPath, () => (menuOpen.value = false))

async function logout() {
  await auth.logout()
  router.push('/login')
}
</script>

<template>
  <div v-if="showShell" class="flex min-h-screen">
    <aside class="hidden w-60 shrink-0 flex-col border-r border-gray-800 bg-gray-950 md:flex">
      <div class="flex items-center gap-2 px-5 py-5 text-lg font-semibold">
        <Network class="h-5 w-5 text-blue-500" /> {{ $t('Portflow') }}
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
          <span v-if="item.badge && notifications.unread" class="ml-auto rounded-full bg-blue-600 px-2 text-xs text-white">{{ notifications.unread > 99 ? '99+' : notifications.unread }}</span>
        </RouterLink>
      </nav>
      <div class="border-t border-gray-800 px-5 py-4 text-sm">
        <div class="text-white">{{ auth.user.name }}</div>
        <div class="text-xs text-gray-500">{{ auth.user.roles?.join(', ') }}</div>
        <button class="mt-3 flex items-center gap-2 text-gray-400 hover:text-white" @click="logout">
          <LogOut class="h-4 w-4" /> {{ $t('Abmelden') }}
        </button>
      </div>
    </aside>
    <!-- min-w-0: breite Tabellen scrollen in ihrer Karte statt die ganze Seite zu verbreitern -->
    <div class="min-w-0 flex-1">
      <header class="sticky top-0 z-30 flex items-center justify-between border-b border-gray-800 bg-gray-950/95 px-2 pb-1 pt-[max(0.25rem,env(safe-area-inset-top))] backdrop-blur md:hidden">
        <RouterLink to="/customers" class="flex items-center gap-2 px-2 font-semibold"><Network class="h-5 w-5 text-blue-500" /> {{ $t('Portflow') }}</RouterLink>
        <div class="flex items-center">
          <RouterLink to="/search" class="p-3 text-gray-400" :title="$t('Suche')" :aria-label="$t('Suche')"><Search class="h-5 w-5" /></RouterLink>
          <RouterLink to="/notifications" class="relative p-3 text-gray-400" :title="$t('Benachrichtigungen')" :aria-label="$t('Benachrichtigungen')"><Bell class="h-5 w-5" /><span v-if="notifications.unread" class="absolute right-2 top-2 h-2 w-2 rounded-full bg-blue-500" /></RouterLink>
          <button class="p-3 text-gray-300" :aria-expanded="menuOpen" :title="$t('Menü')" :aria-label="$t('Menü')" @click="menuOpen = !menuOpen"><component :is="menuOpen ? X : Menu" class="h-6 w-6" /></button>
        </div>
        <Transition name="drawer">
        <nav v-if="menuOpen" class="absolute inset-x-0 top-full max-h-[calc(100vh-4rem)] overflow-y-auto border-b border-gray-800 bg-gray-950 p-2 md:hidden">
          <RouterLink
            v-for="item in nav"
            :key="item.to"
            :to="item.to"
            class="flex items-center gap-3 rounded-lg px-3 py-3 text-gray-300 hover:bg-gray-900"
            active-class="bg-gray-900 text-white"
          >
            <component :is="item.icon" class="h-5 w-5" /> {{ item.label }}
            <span v-if="item.badge && notifications.unread" class="ml-auto rounded-full bg-blue-600 px-2 text-xs text-white">{{ notifications.unread > 99 ? '99+' : notifications.unread }}</span>
          </RouterLink>
          <div class="mt-2 flex items-center justify-between border-t border-gray-800 px-3 pt-3 text-sm">
            <span class="text-gray-400">{{ auth.user.name }}</span>
            <button class="flex items-center gap-2 py-2 text-gray-400" @click="logout"><LogOut class="h-4 w-4" /> {{ $t('Abmelden') }}</button>
          </div>
        </nav>
        </Transition>
      </header>
      <Transition name="fade">
        <div v-if="menuOpen" class="fixed inset-0 z-20 bg-black/60 md:hidden" @click="menuOpen = false" />
      </Transition>
      <main class="mx-auto max-w-6xl p-4 md:p-8">
        <!-- Kurzes Einblenden beim Wechsel der Ansicht; Parameterwechsel (anderes Gerät) bleibt ohne -->
        <RouterView v-slot="{ Component, route: current }">
          <Transition name="page" mode="out-in">
            <div :key="current.name"><component :is="Component" /></div>
          </Transition>
        </RouterView>
      </main>
    </div>
  </div>
  <RouterView v-else />
</template>
