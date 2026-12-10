<script setup>
import { computed, onMounted, ref } from 'vue'
import { Bell, KeyRound, Palette, Send, UserRound } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import ErrorBox from '../components/ErrorBox.vue'
import { browserTimeZone, timeZones } from '../utils/preferences'
import { LOCALES, browserLocale, t } from '../i18n'

const auth = useAuthStore()
const s = ref(null)
const form = ref(null)
const error = ref('')
const notice = ref('')
const allCustomers = computed(() => !form.value?.customer_ids?.length)

async function load() {
  try {
    s.value = (await api.get('/api/v1/me/notification-settings')).data.data
    form.value = { level: s.value.level, mail: s.value.mail, telegram: s.value.telegram, telegram_chat_id: s.value.telegram_chat_id || '', daily_summary: s.value.daily_summary, customer_ids: [...s.value.customer_ids] }
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function save() {
  error.value = ''
  notice.value = ''
  try {
    s.value = (await api.put('/api/v1/me/notification-settings', { ...form.value, telegram_chat_id: form.value.telegram_chat_id || null })).data.data
    notice.value = t('Gespeichert.')
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function test(channel) {
  error.value = ''
  notice.value = ''
  try {
    notice.value = (await api.post('/api/v1/me/notification-settings/test', { channel })).data.message
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// Darstellung und Zeitzone: sofort wirksam und gespeichert
const zones = timeZones()
const themes = { dark: t('Dunkel'), light: t('Hell'), system: t('Wie das System') }
async function setPref(patch) {
  error.value = ''
  notice.value = ''
  try {
    await auth.savePreferences(patch)
    notice.value = t('Gespeichert.')
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// Passwort nur für lokale Konten; FreeIPA-Konten ändern es im Verzeichnis
const pw = ref({ current_password: '', password: '', password_confirmation: '' })
async function changePassword() {
  error.value = ''
  notice.value = ''
  try {
    notice.value = (await api.put('/api/v1/me/password', pw.value)).data.message
    pw.value = { current_password: '', password: '', password_confirmation: '' }
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <h1 class="flex items-center gap-2 text-2xl font-semibold"><UserRound class="h-6 w-6 text-blue-500" /> {{ $t('Konto') }}</h1>
    <div class="card text-sm">
      <div class="font-medium text-white">{{ auth.user.name }}</div>
      <div class="text-gray-400">{{ auth.user.username }}<template v-if="s?.email"> · {{ s.email }}</template> · {{ auth.user.roles?.join(', ') }}</div>
    </div>

    <ErrorBox :message="error" />
    <p v-if="notice" class="text-sm text-green-400">{{ notice }}</p>

    <div class="card space-y-4">
      <h2 class="flex items-center gap-2 text-lg font-semibold"><Palette class="h-5 w-5 text-blue-500" /> {{ $t('Darstellung') }}</h2>
      <div class="grid gap-4 md:grid-cols-3">
        <div>
          <label class="label">{{ $t('Design') }}</label>
          <div class="flex gap-1 rounded-lg border border-gray-800 p-1 text-sm">
            <button v-for="(l, k) in themes" :key="k" type="button" class="flex-1 rounded-md px-3 py-1" :class="auth.user.preferences?.theme === k ? 'bg-gray-800 text-white' : 'text-gray-400 hover:text-white'" @click="setPref({ theme: k })">{{ l }}</button>
          </div>
        </div>
        <div>
          <label class="label">{{ $t('Zeitzone') }}</label>
          <select class="input" :value="auth.user.preferences?.timezone || ''" @change="setPref({ timezone: $event.target.value || null })">
            <option value="">{{ $t('Wie der Browser ({p0})', { p0: browserTimeZone() }) }}</option>
            <option v-for="z in zones" :key="z" :value="z">{{ z }}</option>
          </select>
          <p class="mt-1 text-xs text-gray-500">{{ $t('Für alle Zeitangaben in der Oberfläche. Mails und Telegram nutzen die Zeitzone des Servers.') }}</p>
        </div>
        <div>
          <label class="label" for="locale">{{ $t('Sprache') }}</label>
          <select id="locale" class="input" data-testid="locale" :value="auth.user.preferences?.locale || ''" @change="setPref({ locale: $event.target.value || null })">
            <option value="">{{ $t('Wie der Browser ({p0})', { p0: LOCALES[browserLocale()] }) }}</option>
            <option v-for="(name, code) in LOCALES" :key="code" :value="code">{{ name }}</option>
          </select>
          <p class="mt-1 text-xs text-gray-500">{{ $t('Für Oberfläche und Meldungen. Gespeicherte Texte (z. B. im Journal) bleiben in ihrer Sprache.') }}</p>
        </div>
      </div>
      <label class="flex items-start gap-3 text-sm">
        <input type="checkbox" class="mt-0.5" :checked="auth.user.preferences?.expert === true" @change="setPref({ expert: $event.target.checked })" />
        <span>
          <span class="text-gray-200">{{ $t('Expertenmodus') }}</span>
          <span class="block text-xs text-gray-500">{{ $t('Zeigt technische Angaben: IDs zum Kopieren (für API und CLI), Ist-Werte mit Quelle und Zeitstempel, die Rohdaten der API als JSON und zusätzliche Spalten in der Geräteliste.') }}</span>
        </span>
      </label>
      <p class="text-xs text-gray-500">{{ $t('Die Spaltenauswahl der Tabellen (Knopf „Spalten“) wird ebenfalls im Konto gespeichert.') }}</p>
    </div>

    <form v-if="!auth.user.is_ldap" class="card space-y-4" @submit.prevent="changePassword">
      <h2 class="flex items-center gap-2 text-lg font-semibold"><KeyRound class="h-5 w-5 text-blue-500" /> {{ $t('Passwort') }}</h2>
      <div class="grid gap-3 md:grid-cols-3">
        <div><label class="label">{{ $t('Aktuelles Passwort') }}</label><input v-model="pw.current_password" type="password" autocomplete="current-password" class="input" required /></div>
        <div><label class="label">{{ $t('Neues Passwort') }}</label><input v-model="pw.password" type="password" autocomplete="new-password" minlength="12" class="input" required :placeholder="$t('mind. 12 Zeichen')" /></div>
        <div><label class="label">{{ $t('Wiederholen') }}</label><input v-model="pw.password_confirmation" type="password" autocomplete="new-password" minlength="12" class="input" required /></div>
      </div>
      <div class="flex justify-end"><button class="btn-primary">{{ $t('Passwort ändern') }}</button></div>
    </form>
    <p v-else class="text-xs text-gray-500">{{ $t('Passwort und Zwei-Faktor-Anmeldung (OTP) verwaltest du in FreeIPA. Mit aktivem OTP bei der Anmeldung Passwort und Einmalcode direkt hintereinander eingeben.') }}</p>

    <form v-if="form" class="card space-y-4" @submit.prevent="save">
      <h2 class="flex items-center gap-2 text-lg font-semibold"><Bell class="h-5 w-5 text-blue-500" /> {{ $t('Benachrichtigungen') }}</h2>
      <div>
        <label class="label">{{ $t('Stufe') }}</label>
        <select v-model="form.level" class="input md:w-1/2">
          <option v-for="(l, k) in s.levels" :key="k" :value="k">{{ l }}</option>
        </select>
        <p class="mt-1 text-xs text-gray-500">{{ $t('Minimal: fehlgeschlagene Abgleiche und Änderungen, Sensor offline, neue kritische/hohe Befunde, Fehlversuche am eigenen Konto. Fortschritt: zusätzlich neue Abweichungen, verwaiste Ports und die Tageszusammenfassung. Alles: auch abgeschlossene Scans und Änderungen sowie Entwarnungen.') }}</p>
      </div>
      <div class="grid gap-3 md:grid-cols-2">
        <div class="space-y-2">
          <label class="flex items-center gap-2 text-sm" :class="!s.channels.mail || !s.email ? 'text-gray-500' : 'text-gray-300'">
            <input v-if="s.channels.mail && s.email" v-model="form.mail" type="checkbox" /><input v-else type="checkbox" disabled /> {{ $t('per Mail{p0}', { p0: s.email ? ` an ${s.email}` : $t(' (keine Adresse hinterlegt)') }) }}
          </label>
          <button type="button" class="btn-secondary text-sm" :disabled="!s.channels.mail || !s.email" @click="test('mail')"><Send class="h-4 w-4" /> {{ $t('Test-Mail') }}</button>
        </div>
        <div class="space-y-2">
          <label class="flex items-center gap-2 text-sm" :class="s.channels.telegram ? 'text-gray-300' : 'text-gray-500'">
            <input v-if="s.channels.telegram" v-model="form.telegram" type="checkbox" /><input v-else type="checkbox" disabled /> {{ $t('per Telegram{p0}', { p0: s.channels.telegram ? '' : $t(' (auf dem Server nicht eingerichtet)') }) }}
          </label>
          <div v-if="form.telegram" class="flex gap-2">
            <input v-model="form.telegram_chat_id" class="input flex-1" :placeholder="$t('Chat-ID, z. B. 123456789')" required />
            <button type="button" class="btn-secondary text-sm" :disabled="!s.telegram_chat_id" :title="$t('Erst speichern')" @click="test('telegram')"><Send class="h-4 w-4" /> {{ $t('Test') }}</button>
          </div>
          <p v-if="form.telegram" class="text-xs text-gray-500">{{ $t('Dem Portflow-Bot einmal schreiben; die Chat-ID zeigt z. B. @userinfobot.') }}</p>
        </div>
      </div>
      <label class="flex items-center gap-2 text-sm text-gray-300">
        <input v-model="form.daily_summary" type="checkbox" /> {{ $t('Tageszusammenfassung{p0} (ab Stufe Fortschritt, nur bei Auffälligkeiten)', { p0: s.daily_at ? $t(' um {time} Uhr', { time: s.daily_at }) : '' }) }}
      </label>
      <div>
        <label class="label">{{ $t('Kunden') }}</label>
        <p class="mb-2 text-xs text-gray-500">{{ $t('{p0} Auswahl schränkt ein.', { p0: allCustomers ? $t('Alle Kunden, die du sehen darfst.') : $t('{n} ausgewählt.', { n: form.customer_ids.length }) }) }}</p>
        <div class="grid max-h-56 gap-1 overflow-y-auto text-sm text-gray-300 md:grid-cols-3">
          <label v-for="c in s.customers" :key="c.id" class="flex items-center gap-2"><input v-model="form.customer_ids" type="checkbox" :value="c.id" /> {{ c.name }}</label>
        </div>
      </div>
      <p class="text-xs text-gray-500">{{ $t('In der Oberfläche (Glocke) erscheint jede Benachrichtigung deiner Stufe, unabhängig von Mail und Telegram.') }}</p>
      <div class="flex justify-end"><button class="btn-primary">{{ $t('Speichern') }}</button></div>
    </form>
  </div>
</template>
