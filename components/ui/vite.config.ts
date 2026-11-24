import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'
import './src/tests/setup' // polyfill for the reporter, which runs in this (main) process

export default defineConfig({
  plugins: [vue()],
  resolve: { alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) } },
  server: {
    host: '127.0.0.1',
    port: 5173,
    // /dbadmin: in development the control plane shows a notice instead of the tool (in production the edge forwards into the cell)
    // /ws and /stream: the stream relay (nexus-relay: terminal WebSocket, binary file up-/download). The Host header stays that of the dev server,
    // so the relay's same-origin check passes; without a running relay the UI falls back (text upload, "unavailable" hint)
    proxy: {
      '/api': 'http://127.0.0.1:8080',
      '/dbadmin': 'http://127.0.0.1:8080',
      '/webmail': 'http://127.0.0.1:8080',
      '/__default-pages': 'http://127.0.0.1:8080',
      '/ws': { target: 'http://127.0.0.1:7720', ws: true },
      '/stream': 'http://127.0.0.1:7720',
    },
  },
  test: { environment: 'node', setupFiles: ['./src/tests/setup.ts'] },
})
