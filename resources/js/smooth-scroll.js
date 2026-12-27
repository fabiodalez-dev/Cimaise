// Use native page scrolling. Dedicated layouts own their own motion.
import { initLinkPrefetch } from './utils/link-prefetch.js'
if (typeof window !== 'undefined') initLinkPrefetch()

// Helpers to pause/resume Lenis (used by lightbox)
export function pauseLenis() {
  if (typeof window !== 'undefined' && window.lenisInstance && typeof window.lenisInstance.stop === 'function') {
    window.lenisInstance.stop()
  }
}

export function resumeLenis() {
  if (typeof window !== 'undefined' && window.lenisInstance && typeof window.lenisInstance.start === 'function') {
    window.lenisInstance.start()
  }
}
