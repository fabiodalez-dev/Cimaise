/**
 * Tailwind config for the FRONTEND CSS bundle (resources/app.css via @config).
 *
 * Content is limited to the templates/scripts that render visitor-facing
 * pages, so admin-only utilities no longer bloat the public app.css.
 * Plugins are included because custom-templates-pro (and friends) render
 * frontend output; the installer is included because public/installer.php
 * links assets/app.css directly.
 *
 * @type {import('tailwindcss').Config}
 */
const preset = require('./tailwind.preset.js');

module.exports = {
  presets: [preset],
  // Templates written by users are not in the sources scanned below, and the
  // plugin guides have always offered these utilities.
  safelist: [
    ...preset.safelist,
    { pattern: /^grid-cols-[1-6]$/, variants: ['sm', 'md', 'lg', 'xl'] },
    { pattern: /^gap-(1|2|3|4|6|8)$/ },
    { pattern: /^(p|px|py|m|mx|my|mt|mb)-(1|2|3|4|6|8)$/ },
    { pattern: /^max-w-(3xl|4xl|5xl|6xl|7xl)$/ },
    'aspect-square', 'aspect-video', 'aspect-[3/4]', 'aspect-[4/3]', 'aspect-[3/2]', 'aspect-[2/3]',
    'line-clamp-1', 'line-clamp-2', 'line-clamp-3', 'whitespace-nowrap',
  ],
  content: [
    './app/Views/frontend/**/*.twig',
    './app/Views/errors/**/*.twig',
    './app/Views/installer/**/*.twig',
    './app/Views/partials/**/*.twig',
    './plugins/**/*.{twig,php}',
    './plugins/custom-templates-pro/guides/**/*.{md,txt}',
    './resources/js/**/*.{js,ts}',
    './public/assets/js/**/*.js',
    './public/installer.php',
  ],
}
