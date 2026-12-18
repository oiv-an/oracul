import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import { fileURLToPath, URL } from 'node:url'

export default defineConfig(({ command }) => ({
  plugins: [react()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },

  // Production: base = /frontend/ (React живёт в backend/public/frontend/)
  // Dev: base = / (стандартный Vite dev server)
  base: command === 'build' ? '/frontend/' : '/',

  optimizeDeps: {
    entries: ['index.html'],
  },
  build: {
    // ⚠️ КРИТИЧНО: Билд идёт прямо в backend/public/frontend/
    // Без этого — сборка улетит в dist/ и деплой сломается
    outDir: '../backend/public/frontend',
    emptyOutDir: true,
    rolldownOptions: {
      input: fileURLToPath(new URL('./index.html', import.meta.url)),
    },
  },

  // Windows: иногда Vite биндится только на ::1
  server: {
    host: '127.0.0.1',
    proxy: {
      // Проксируем /api/* на PHP бэкенд (локальная разработка)
      '/api': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
    },
  },
}))
