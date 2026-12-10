import { defineStore } from 'pinia'
import api from '../utils/api'
import { applyPreferences } from '../utils/preferences'
import { applyLocale } from '../i18n'

export const useAuthStore = defineStore('auth', {
  state: () => ({ user: null, checked: false }),
  getters: {
    permissions: (s) => s.user?.permissions ?? [],
    can: (s) => (permission) => (s.user?.permissions ?? []).includes(permission),
  },
  actions: {
    async fetchUser() {
      try {
        const { data } = await api.get('/api/user')
        this.user = data.data
        // Sprache des Kontos; weicht sie ab, lädt die Seite neu
        if (applyLocale(this.user?.preferences?.locale ?? null)) return new Promise(() => {})
        applyPreferences(this.user?.preferences)
      } catch {
        this.user = null
      } finally {
        this.checked = true
      }
      return this.user
    },
    async login(login, password, remember = false) {
      await api.get('/sanctum/csrf-cookie')
      await api.post('/login-spa', { login, password, remember })
      return this.fetchUser()
    },
    /** Einstellungen sofort anwenden, dann speichern (Spaltenauswahl, Design, Zeitzone) */
    async savePreferences(patch) {
      if (!this.user) return
      const prev = this.user.preferences
      const next = { ...prev, ...patch, columns: { ...(prev?.columns || {}) } }
      for (const [table, cols] of Object.entries(patch.columns || {})) {
        if (cols === null) delete next.columns[table]
        else next.columns[table] = cols
      }
      this.user.preferences = next
      applyPreferences(next)
      try {
        const { data } = await api.patch('/api/v1/me/preferences', patch)
        this.user.preferences = data.data
        // Sprache erst nach dem Speichern wechseln (Neuladen)
        if ('locale' in patch) applyLocale(data.data.locale ?? null)
      } catch (e) {
        this.user.preferences = prev
        applyPreferences(prev)
        throw e
      }
    },
    async logout() {
      try {
        await api.post('/logout-spa')
      } finally {
        this.user = null
      }
    },
  },
})
