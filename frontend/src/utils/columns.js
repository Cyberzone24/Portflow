import { computed } from 'vue'
import { useAuthStore } from '../stores/auth'

/**
 * Spaltenauswahl je Tabelle, im Benutzerkonto gespeichert.
 * defs: [{ key, label, fixed?: true (immer sichtbar), default?: false (anfangs ausgeblendet) }]
 * oder eine Funktion, die sie liefert (z. B. mit eigenen Feldern, die erst nachgeladen werden)
 */
export function useColumns(table, defsOrFn) {
  const auth = useAuthStore()
  const list = computed(() => (typeof defsOrFn === 'function' ? defsOrFn() : defsOrFn))
  const saved = computed(() => auth.user?.preferences?.columns?.[table] ?? null)
  const visible = computed(() => new Set(list.value.filter((d) => d.fixed || (saved.value ? saved.value.includes(d.key) : d.default !== false)).map((d) => d.key)))

  function show(key) {
    return visible.value.has(key)
  }
  function toggle(key) {
    const next = new Set(visible.value)
    next.has(key) ? next.delete(key) : next.add(key)
    auth.savePreferences({ columns: { [table]: list.value.filter((d) => !d.fixed && next.has(d.key)).map((d) => d.key) } })
  }
  function reset() {
    auth.savePreferences({ columns: { [table]: null } })
  }
  const count = computed(() => visible.value.size)

  return {
    get defs() {
      return list.value
    },
    visible,
    show,
    toggle,
    reset,
    count,
    customized: computed(() => saved.value !== null),
  }
}
