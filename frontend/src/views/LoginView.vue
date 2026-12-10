<script setup>
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { LogIn, Network } from '@lucide/vue'
import { useAuthStore } from '../stores/auth'
import { errorMessage } from '../utils/api'
import { t } from '../i18n'

const auth = useAuthStore()
const router = useRouter()
const route = useRoute()
const login = ref('')
const password = ref('')
const remember = ref(false)
const error = ref('')
const busy = ref(false)

async function submit() {
  error.value = ''
  busy.value = true
  try {
    await auth.login(login.value, password.value, remember.value)
    router.push(typeof route.query.redirect === 'string' ? route.query.redirect : '/customers')
  } catch (e) {
    error.value = errorMessage(e, t('Anmeldung fehlgeschlagen.'))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex min-h-screen items-center justify-center p-4">
    <form class="card w-full max-w-sm space-y-4 p-6" @submit.prevent="submit">
      <div class="flex items-center gap-2 text-xl font-semibold">
        <Network class="h-6 w-6 text-blue-500" /> {{ $t('Portflow') }}
      </div>
      <p class="text-sm text-gray-400">{{ $t('Anmeldung mit dem Cyberzone-Konto (FreeIPA).') }}</p>
      <div>
        <label class="label" for="login">{{ $t('Benutzername oder E-Mail') }}</label>
        <input id="login" v-model="login" class="input" autocomplete="username" required autofocus />
      </div>
      <div>
        <label class="label" for="password">{{ $t('Passwort') }}</label>
        <input id="password" v-model="password" type="password" class="input" autocomplete="current-password" required />
        <p class="mt-1 text-xs text-gray-500">{{ $t('Mit Einmalcode (OTP): Passwort und Code direkt hintereinander.') }}</p>
      </div>
      <label class="flex items-center gap-2 text-sm text-gray-400">
        <input v-model="remember" type="checkbox" class="rounded border-gray-700 bg-gray-900" /> {{ $t('Angemeldet bleiben') }}
      </label>
      <p v-if="error" class="rounded-lg border border-red-900 bg-red-950/50 px-3 py-2 text-sm text-red-300">{{ error }}</p>
      <button class="btn-primary w-full justify-center" :disabled="busy"><LogIn class="h-4 w-4" /> {{ $t('Anmelden') }}</button>
    </form>
  </div>
</template>
