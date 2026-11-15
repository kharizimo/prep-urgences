import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vite'

// https://vite.dev/config/
export default defineConfig({
  plugins: [vue({
      template: {
        compilerOptions: {
          // Indique à Vue de traiter "marquee" comme un élément HTML brut
          isCustomElement: (tag) => tag === 'marquee'
        }
      }
    })],
  server: {
    proxy: {
      '/api': {
        target: 'http://localhost/www/digi-maturity/prep-urgences',
        changeOrigin: true,
        rewrite: (path) => path.replace(/^\/api/, '/api')
      }
    }
  }
})
