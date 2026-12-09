import { computed } from 'vue'
import { useAuthStore } from '../stores/auth'

/**
 * Spaltenauswahl je Tabelle, im Benutzerkonto gespeichert.
 * defs: [{ key, label, fixed?: true (immer sichtbar), default?: false (anfangs ausgeblendet) }]
 */
export function useColumns(table, defs) {
  const auth = useAuthStore()
  const saved = computed(() => auth.user?.preferences?.columns?.[table] ?? null)
  const visible = computed(() => new Set(defs.filter((d) => d.fixed || (saved.value ? saved.value.includes(d.key) : d.default !== false)).map((d) => d.key)))

  function show(key) {
    return visible.value.has(key)
  }
  function toggle(key) {
    const next = new Set(visible.value)
    next.has(key) ? next.delete(key) : next.add(key)
    auth.savePreferences({ columns: { [table]: defs.filter((d) => !d.fixed && next.has(d.key)).map((d) => d.key) } })
  }
  function reset() {
    auth.savePreferences({ columns: { [table]: null } })
  }
  const count = computed(() => visible.value.size)

  return { defs, visible, show, toggle, reset, count, customized: computed(() => saved.value !== null) }
}
