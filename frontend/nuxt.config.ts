import { env } from 'node:process'

const api = env.API_UPSTREAM || 'http://127.0.0.1:8000'
export default defineNuxtConfig({
  ssr: false,
  modules: ['@nuxt/ui', '@pinia/nuxt'],
  css: ['~/assets/css/main.css'],
  colorMode: false,
  ui: { fonts: false },
  routeRules: {
    '/api/**': { proxy: api + '/api/**' },
    '/sanctum/**': { proxy: api + '/sanctum/**' },
  },
  app: { head: {
    title: 'DriveBox — Личный диск',
    link: [{ rel: 'icon', href: '/drivebox-icon.png', type: 'image/png', sizes: '48x48' }],
    meta: [{ name: 'description', content: 'Файлы, папки и безопасный общий доступ.' }, { name: 'theme-color', content: '#f7f9fd' }],
  } },
  compatibilityDate: '2025-11-01',
})
