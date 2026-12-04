import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '../stores/auth'

const routes = [
  { path: '/login', name: 'login', component: () => import('../views/LoginView.vue'), meta: { guest: true } },
  { path: '/', redirect: '/customers' },
  { path: '/customers', name: 'customers', component: () => import('../views/CustomersView.vue') },
  { path: '/customers/:id', name: 'customer', component: () => import('../views/CustomerDetailView.vue'), props: true },
  { path: '/settings/tokens', name: 'tokens', component: () => import('../views/TokensView.vue') },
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
