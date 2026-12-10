import axios from 'axios'
import { locale, t } from '../i18n'

function getCookie(name) {
  const value = `; ${document.cookie}`
  const parts = value.split(`; ${name}=`)
  if (parts.length === 2) return decodeURIComponent(parts.pop().split(';').shift())
}

// „same-origin“ (Docker-Abbild und Vite-Proxy): API unter derselben Adresse wie die App
const api = axios.create({
  baseURL: !import.meta.env.VITE_API_URL || import.meta.env.VITE_API_URL === 'same-origin' ? '' : import.meta.env.VITE_API_URL,
  withCredentials: true,
  // Sprache der Server-Meldungen = Sprache der Oberfläche (#11)
  headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Accept-Language': locale },
})

api.interceptors.request.use((config) => {
  const token = getCookie('XSRF-TOKEN')
  if (token) config.headers['X-XSRF-TOKEN'] = token
  return config
})

api.interceptors.response.use(
  (response) => response,
  (error) => {
    // Sitzung abgelaufen → zur Anmeldung (außer bei der Login-Prüfung selbst)
    const isAuthCheck = error.config?.url?.endsWith('/api/user')
    if ([401, 419].includes(error.response?.status) && !isAuthCheck && window.location.pathname !== '/login') {
      window.location.href = '/login'
    }
    return Promise.reject(error)
  },
)

/** Fehlermeldung aus einer Laravel-Antwort (Validierung oder message) */
export function errorMessage(error, fallback = t('Unbekannter Fehler')) {
  const data = error?.response?.data
  if (data?.errors) return Object.values(data.errors).flat().join(' ')
  return data?.message || error?.message || fallback
}

export default api
