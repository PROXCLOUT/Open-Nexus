import { fileURLToPath, URL } from 'node:url'
import { defineConfig } from 'vitest/config'
import vue from '@vitejs/plugin-vue'
import './src/tests/setup' // polyfill for the reporter, which runs in this (main) process

const API = `http://127.0.0.1:${process.env.NEXUS_API_PORT ?? 8080}`

export default defineConfig({
  worker: { format: 'es' }, // Monaco workers (module workers; no CDN)
  plugins: [vue()],
  // Build: no source maps and no gzip size report (both cost time and memory on an 8 GB VM); Monaco is one large lazy chunk by design.
  build: { sourcemap: false, reportCompressedSize: false, chunkSizeWarningLimit: 4000 },
  resolve: { alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) } },
  server: {
    host: '127.0.0.1',
    port: Number(process.env.NEXUS_UI_PORT ?? 5173),
    // Panel über den Cloudflare-Tunnel (z. B. panel.beispiel.de): erlaubte Host-Namen kommagetrennt in NEXUS_UI_ALLOWED_HOSTS
    allowedHosts: process.env.NEXUS_UI_ALLOWED_HOSTS ? process.env.NEXUS_UI_ALLOWED_HOSTS.split(',') : undefined,
    // /dbadmin: in development the control plane shows a notice instead of the tool (in production the edge forwards into the cell)
    // /ws and /stream: the stream relay (nexus-relay: terminal WebSocket, binary file up-/download). The Host header stays that of the dev server,
    // so the relay's same-origin check passes; without a running relay the UI falls back (text upload, "unavailable" hint)
    proxy: {
      '/api': API,
      '/dbadmin': API,
      '/webmail': API,
      '/__default-pages': API,
      '/ws': { target: 'http://127.0.0.1:7720', ws: true },
      '/stream': 'http://127.0.0.1:7720',
    },
  },
  test: { environment: 'node', setupFiles: ['./src/tests/setup.ts'] },
})
