import { defineConfig } from 'vite';

// Saída em public/viewer: servida pelo próprio Laravel (mesma origem, CSP 'self').
export default defineConfig({
  base: '/viewer/',
  build: {
    outDir: '../public/viewer',
    emptyOutDir: true,
    manifest: true,
    target: 'es2022',
    rollupOptions: { input: { main: 'src/main.js', surface: 'src/surface.js', studio: 'src/studio.js', ceph: 'src/ceph.js' } },
    chunkSizeWarningLimit: 6000,
  },
  worker: { format: 'es' },
});
