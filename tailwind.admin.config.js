/**
 * Tailwind config for the ADMIN CSS bundle (resources/admin-app.css, imported
 * by resources/admin.js, via @config).
 *
 * The admin panel keeps loading app.css for the shared base layer (CSS
 * variables, element resets); this build supplies the admin-only utilities
 * and component classes that the frontend-purged app.css no longer contains.
 *
 * @type {import('tailwindcss').Config}
 */
const preset = require('./tailwind.preset.js');

const neutral = {
  50: '#f7f8fa', 100: '#f1f2f5', 200: '#e5e7ed', 300: '#d1d5df', 400: '#8b91a1',
  500: '#687083', 600: '#52596b', 700: '#373f50', 800: '#262b39', 900: '#171b26',
};
const accent = {
  50: '#f3f5ff', 100: '#e9edff', 200: '#d4daff', 300: '#acb8ff', 400: '#8291fa',
  500: '#5364ea', 600: '#4252d9', 700: '#3644bc', 800: '#2d3995', 900: '#252e73',
};

module.exports = {
  presets: [preset],
  safelist: preset.safelist,
  theme: {
    extend: {
      colors: {
        black: neutral[900], gray: neutral, primary: neutral, accent,
        blue: accent, sky: accent, indigo: accent, purple: accent,
        violet: accent, fuchsia: accent, pink: accent,
        red: {
          50: '#fbeae6', 100: '#f6d2c8', 200: '#eaa996', 300: '#dd7d63', 400: '#c75940',
          500: '#b4452f', 600: '#9c3826', 700: '#7e2c1e', 800: '#65241a', 900: '#4f1d15',
        },
        rose: {
          50: '#fbeae6', 100: '#f6d2c8', 200: '#eaa996', 300: '#dd7d63', 400: '#c75940',
          500: '#b4452f', 600: '#9c3826', 700: '#7e2c1e', 800: '#65241a', 900: '#4f1d15',
        },
        // Keep success states distinct from the navigation accent.
        green: {
          50: '#eef3f0', 100: '#dde9e3', 200: '#c3d6cc', 300: '#a2c2b3', 400: '#84ab98',
          500: '#6b9080', 600: '#557667', 700: '#445f53', 800: '#33473e', 900: '#26352f',
        },
        emerald: {
          50: '#eef3f0', 100: '#dde9e3', 200: '#c3d6cc', 300: '#a2c2b3', 400: '#84ab98',
          500: '#6b9080', 600: '#557667', 700: '#445f53', 800: '#33473e', 900: '#26352f',
        },
        // Warnings → the system amber (no stock yellow).
        yellow: {
          50: '#fdf6e8', 100: '#f9e9c4', 200: '#f2d18a', 300: '#ecbe5f', 400: '#ebb552',
          500: '#d99a2f', 600: '#b97f1c', 700: '#8a5e0d', 800: '#6b4a0a', 900: '#4f3607',
        },
      },
    },
  },
  content: [
    './app/Views/admin/**/*.twig',
    './app/Views/partials/**/*.twig',
    './plugins/**/*.{twig,php}',
    './resources/admin.js',
  ],
}
