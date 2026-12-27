import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// Dev proxy: Laravel API on cPanel/local :8000. Production serves the SPA
// static behind Cloudflare with /api proxied to the same origin.
export default defineConfig({
  plugins: [react()],
  server: { proxy: { '/api': 'http://127.0.0.1:8000' } },
  build: { target: 'es2020', cssCodeSplit: true, reportCompressedSize: true },
});
