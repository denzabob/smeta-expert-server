import type { RouteRecordRaw } from 'vue-router'

const Screen = { render: () => null }

export const cryptoRoutes: RouteRecordRaw[] = [
  {
    path: 'app/crypto',
    component: () => import('./pages/CryptoWorkspace.vue'),
    redirect: { name: 'crypto-sign' },
    meta: { requiresAuth: true, requiresCrypto: true, title: 'Призма Крипто' },
    children: [
      { path: 'sign', name: 'crypto-sign', component: Screen },
      { path: 'verify', name: 'crypto-verify', component: Screen },
      { path: 'setup', name: 'crypto-setup', component: Screen },
    ],
  },
]
