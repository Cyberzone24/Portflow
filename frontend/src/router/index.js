import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '../stores/auth'

const routes = [
  { path: '/login', name: 'login', component: () => import('../views/LoginView.vue'), meta: { guest: true } },
  { path: '/', redirect: '/customers' },
  { path: '/customers', name: 'customers', component: () => import('../views/CustomersView.vue') },
  { path: '/customers/:id', name: 'customer', component: () => import('../views/CustomerDetailView.vue'), props: true },
  { path: '/customers/:id/locations', name: 'customer-locations', component: () => import('../views/LocationsView.vue'), props: true },
  { path: '/customers/:id/devices', name: 'customer-devices', component: () => import('../views/DevicesView.vue'), props: true },
  { path: '/customers/:id/portview', name: 'customer-portview', component: () => import('../views/PortviewView.vue'), props: true },
  { path: '/customers/:id/drift', name: 'customer-drift', component: () => import('../views/DriftView.vue'), props: true },
  { path: '/customers/:id/networks', name: 'customer-networks', component: () => import('../views/NetworksView.vue'), props: true },
  { path: '/customers/:id/security', name: 'customer-security', component: () => import('../views/SecurityView.vue'), props: true },
  { path: '/customers/:id/scans', name: 'customer-scans', component: () => import('../views/ScansView.vue'), props: true },
  { path: '/customers/:id/stats', name: 'customer-stats', component: () => import('../views/StatsView.vue'), props: true },
  { path: '/customers/:id/reports', name: 'customer-reports', component: () => import('../views/ReportsView.vue'), props: true },
  { path: '/customers/:id/topology', name: 'customer-topology', component: () => import('../views/TopologyView.vue'), props: true },
  { path: '/customers/:id/automation', name: 'customer-automation', component: () => import('../views/AutomationView.vue'), props: true },
  { path: '/customers/:id/journal', name: 'customer-journal', component: () => import('../views/JournalView.vue'), props: true },
  { path: '/customers/:id/exchange', name: 'customer-exchange', component: () => import('../views/ExchangeView.vue'), props: true },
  { path: '/customers/:id/record', name: 'customer-record', component: () => import('../views/RecordLinkView.vue'), props: true },
  { path: '/devices/:id', name: 'device', component: () => import('../views/DeviceView.vue'), props: true },
  { path: '/locations/:id/3d', name: 'location-3d', component: () => import('../views/Scene3DView.vue'), props: true },
  { path: '/search', name: 'search', component: () => import('../views/SearchView.vue') },
  { path: '/settings/tokens', name: 'tokens', component: () => import('../views/TokensView.vue') },
  { path: '/settings/api', name: 'api-docs', component: () => import('../views/ApiDocsView.vue') },
  { path: '/settings/account', name: 'account', component: () => import('../views/AccountView.vue') },
  { path: '/notifications', name: 'notifications', component: () => import('../views/NotificationsView.vue') },
  { path: '/settings/fields', name: 'custom-fields', component: () => import('../views/CustomFieldsView.vue') },
  { path: '/settings/templates', name: 'templates', component: () => import('../views/TemplatesView.vue') },
  { path: '/settings/users', name: 'users', component: () => import('../views/UsersView.vue'), meta: { permission: 'users.manage' } },
  {
    path: '/settings/integrations',
    name: 'integrations',
    component: () => import('../views/IntegrationsView.vue'),
    meta: { permission: 'integrations.manage' },
  },
  { path: '/:pathMatch(.*)*', redirect: '/customers' },
]

const router = createRouter({ history: createWebHistory(), routes })

router.beforeEach(async (to) => {
  const auth = useAuthStore()
  if (!auth.checked) await auth.fetchUser()
  if (to.meta.guest) return auth.user ? '/customers' : true
  if (!auth.user) return { name: 'login', query: { redirect: to.fullPath } }
  if (to.meta.permission && !auth.can(to.meta.permission)) return '/customers'
  return true
})

export default router
