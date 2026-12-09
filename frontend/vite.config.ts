import fs from 'node:fs';
import path from 'node:path';
import { defineConfig, type Plugin } from 'vite';
import react from '@vitejs/plugin-react';

/**
 * Mirrors built Vite assets from public/app/assets into public/assets so
 * requests to /assets/* resolve directly as static files even behind Nginx.
 */
function mirrorRootAssetsPlugin(): Plugin {
  return {
    name: 'mirror-root-assets',
    closeBundle() {
      const appAssetsDir = path.resolve(__dirname, '../public/app/assets');
      const rootAssetsDir = path.resolve(__dirname, '../public/assets');
      if (!fs.existsSync(appAssetsDir)) {
        return;
      }
      fs.rmSync(rootAssetsDir, { recursive: true, force: true });
      fs.mkdirSync(rootAssetsDir, { recursive: true });
      fs.cpSync(appAssetsDir, rootAssetsDir, { recursive: true });
    },
  };
}

export default defineConfig({
  plugins: [react(), mirrorRootAssetsPlugin()],
  base: '/',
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
      '/img': { target: 'http://localhost', changeOrigin: true },
      '/pics': { target: 'http://localhost', changeOrigin: true },
    },
  },
});
