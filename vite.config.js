import { defineConfig } from 'vite'
import path from 'path'
import fs from 'fs'

// Plugin to clean stale hashed build artifacts while preserving vendor/ directory
function cleanStaleBuilds() {
  return {
    name: 'clean-stale-builds',
    // The installer and the service worker also use stable CSS URLs.
    writeBundle({ dir }, bundle) {
      for (const asset of Object.values(bundle)) {
        if (asset.type !== 'asset') continue
        const match = /^(admin-app|app)-[A-Za-z0-9_-]+\.css$/.exec(asset.fileName)
        if (match) fs.copyFileSync(path.join(dir, asset.fileName), path.join(dir, match[1] + '.css'))
      }

      // Keep the previous build live until the replacement manifest is written.
      // Match only the hashed bundles managed by this build.
      for (const folder of ['', 'js']) {
        const location = path.join(dir, folder)
        if (!fs.existsSync(location)) continue
        const hashed = folder === 'js'
          ? /^.+-[A-Za-z0-9_-]{8}\.js$/
          : /^(admin-app|admin|album-pages|album-series|app|archive|frontend|rich-editor)-[A-Za-z0-9_-]{8}\.(js|css)$/
        for (const file of fs.readdirSync(location)) {
          if (hashed.test(file) && !bundle[path.posix.join(folder, file)]) {
            fs.unlinkSync(path.join(location, file))
          }
        }
      }
    }
  }
}

// Optimized Vite config for performance
export default defineConfig({
  // Resolve dynamic imports and CSS relative to the entry, including
  // installations served under a subdirectory.
  base: './',
  plugins: [cleanStaleBuilds()],
  build: {
    outDir: 'public/assets',
    emptyOutDir: false, // don't wipe vendor/ and other static assets
    copyPublicDir: false, // avoid duplicating /public into /public/assets
    manifest: true, // Generate manifest.json for cache-busting hashed filenames
    // Optimize build for production
    minify: 'terser',
    terserOptions: {
      compress: {
        drop_console: true, // Remove console.log in production
        drop_debugger: true,
      },
    },
    // Enable source maps only in development
    sourcemap: false,
    // Optimize chunk size
    chunkSizeWarningLimit: 1000,
    // CSS code splitting
    cssCodeSplit: true,
    rollupOptions: {
      input: {
        'js/album-series': path.resolve(__dirname, 'resources/js/album-series.js'),
        'js/album-preview': path.resolve(__dirname, 'resources/js/album-preview.js'),
        'album-pages': path.resolve(__dirname, 'resources/album-pages.css'),
        'archive': path.resolve(__dirname, 'resources/archive.css'),
        'js/archive': path.resolve(__dirname, 'resources/js/archive.js'),
        'album-series': path.resolve(__dirname, 'resources/album-series.css'),
        'js/hero': path.resolve(__dirname, 'resources/js/hero.js'),
        'js/home': path.resolve(__dirname, 'resources/js/home.js'),
        'js/home-masonry': path.resolve(__dirname, 'resources/js/home-masonry.js'),
        'js/home-modern': path.resolve(__dirname, 'resources/js/home-modern.js'),
        'js/home-gallery': path.resolve(__dirname, 'resources/js/home-gallery.js'),
        'js/smooth-scroll': path.resolve(__dirname, 'resources/js/smooth-scroll.js'),
        'admin': path.resolve(__dirname, 'resources/admin.js'),
        'admin-app': path.resolve(__dirname, 'resources/admin-app.css'),
        'app': path.resolve(__dirname, 'resources/app.css'),
        'frontend': path.resolve(__dirname, 'resources/frontend.css'),
      },
      output: {
        // Use content hash in filenames for cache-busting
        // Manifest.json maps original names to hashed names for template resolution
        // Note: [name] includes the input key (e.g., 'js/hero'), so no prefix needed
        entryFileNames: '[name]-[hash].js',
        assetFileNames: '[name]-[hash][extname]',
        // Put chunks in js/ folder (not default assets/ to avoid /assets/assets/ path)
        chunkFileNames: 'js/[name]-[hash].js',
        // Optimize chunk splitting for better caching
        manualChunks: undefined,
      },
    },
  },
  // CSS optimization
  css: {
    devSourcemap: false,
  },
  // Server optimization for development
  server: {
    hmr: {
      overlay: false,
    },
  },
})
