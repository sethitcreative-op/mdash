import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

export default defineConfig({
  plugins: [react()],
  base: '/app/',
  build: {
    outDir: '../public/app',
    emptyOutDir: true,
    sourcemap: false,
  },
  server: {
    port: 5173,
    proxy: {
      '/api': { target: 'http://localhost', changeOrigin: true },
      '/table_settings': { target: 'http://localhost', changeOrigin: true },
      '/access': { target: 'http://localhost', changeOrigin: true },
      '/login.php': { target: 'http://localhost', changeOrigin: true },
      '/img': { target: 'http://localhost', changeOrigin: true },
      '/pics': { target: 'http://localhost', changeOrigin: true },
    },
  },
});
