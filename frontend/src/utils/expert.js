// Expertenmodus (#39): zeigt IDs, Quellen, Zeitstempel und Rohdaten aus der API; im Konto umschaltbar
import { computed } from 'vue'
import { useAuthStore } from '../stores/auth'

export function useExpert() {
  const auth = useAuthStore()
  return computed(() => auth.user?.preferences?.expert === true)
}
