import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// Dev proxy: Laravel API on cPanel/local :8000. Production serves the SPA
// static behind Cloudflare with /api proxied to the same origin.
//
// Bundle budget (perf P0-1, CI owned by ops): initial JS gzip
// (index + vendor chunks) must stay <= 100 kB; hard fail > 120 kB.
// Vendor chunk isolates react/react-dom so app deploys don't bust the
// framework cache on slow networks.
export default defineConfig({
  plugins: [react()],
  server: { proxy: { '/api': 'http://127.0.0.1:8000' } },
  build: {
    target: 'es2020',
    cssCodeSplit: true,
    reportCompressedSize: true,
    rollupOptions: {
      output: {
        manualChunks(id: string) {
          if (id.includes('node_modules/react') || id.includes('node_modules/scheduler')) {
            return 'vendor';
          }
          return undefined;
        },
      },
    },
  },
});
