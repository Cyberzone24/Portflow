import { defineStore } from 'pinia'
import api from '../utils/api'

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
    async logout() {
      try {
        await api.post('/logout-spa')
      } finally {
        this.user = null
      }
    },
  },
})
