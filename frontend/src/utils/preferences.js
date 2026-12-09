/**
 * Persönliche Darstellung: Design (hell/dunkel/System) und Zeitzone. Das Design wird zusätzlich lokal
 * gemerkt, damit die Anmeldeseite nicht erst dunkel aufblitzt.
 */
import { setDisplayTimeZone } from './network'

const media = typeof window !== 'undefined' && window.matchMedia ? window.matchMedia('(prefers-color-scheme: light)') : null
let current = 'dark'

function resolve(theme) {
  return theme === 'system' ? (media?.matches ? 'light' : 'dark') : theme === 'light' ? 'light' : 'dark'
}

export function applyTheme(theme) {
  current = theme || 'dark'
  const mode = resolve(current)
  document.documentElement.classList.toggle('light', mode === 'light')
  document.documentElement.classList.toggle('dark', mode === 'dark')
  try {
    localStorage.setItem('portflow.theme', current)
  } catch {
    /* privater Modus */
  }
}

media?.addEventListener?.('change', () => current === 'system' && applyTheme('system'))

export function applyStoredTheme() {
  let stored = null
  try {
    stored = localStorage.getItem('portflow.theme')
  } catch {
    /* privater Modus */
  }
  applyTheme(stored || 'dark')
}

export function applyPreferences(prefs) {
  if (!prefs) return
  applyTheme(prefs.theme)
  setDisplayTimeZone(prefs.timezone)
}

export function browserTimeZone() {
  return Intl.DateTimeFormat().resolvedOptions().timeZone
}

export function timeZones() {
  return typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : [browserTimeZone(), 'UTC']
}
