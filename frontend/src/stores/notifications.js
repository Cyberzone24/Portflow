import { defineStore } from 'pinia'
import api from '../utils/api'

// Zähler ungelesener Benachrichtigungen (Navigation), alle 60 s aktualisiert
export const useNotificationStore = defineStore('notifications', {
  state: () => ({ unread: 0, timer: null }),
  actions: {
    async refresh() {
      try {
        const { data } = await api.get('/api/v1/me/notifications', { params: { unread: 1, per_page: 1 } })
        this.unread = data.meta.unread
      } catch {
        // still: Anzeige ist nur ein Hinweis
      }
    },
    start() {
      if (this.timer) return
      this.refresh()
      this.timer = setInterval(() => this.refresh(), 60000)
    },
    stop() {
      clearInterval(this.timer)
      this.timer = null
      this.unread = 0
    },
  },
})
