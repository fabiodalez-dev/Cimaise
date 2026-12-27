# Cimaise Admin

The admin uses Inter, neutral surfaces and an indigo accent. Album covers provide the main visual focus. Keep the public site's typography and colors independent.

## Scope and build

The admin loads the shared `app.css` base followed by `resources/admin-app.css`. Define admin tokens in `:root` and `html.dark` in the admin entry. Use `tailwind.admin.config.js` for admin utility colors. Keep public defaults in `resources/app.css` and `tailwind.preset.js`.

Build with `npm run build`. Vite writes the hashed stylesheet and `public/assets/.vite/manifest.json`. Check that the fallback `public/assets/admin-app.css` matches the file resolved by `vite_asset('admin-app.css')`. Refresh the affected Twig cache entries when template auto-reload is off.

## Color

| Token | Light | Dark | Use |
| --- | --- | --- | --- |
| `--color-bg-primary` | #fff | #111217 | Workspace |
| `--color-bg-secondary` | #fff | #191b23 | Cards, fields, menus |
| `--rail` | #f7f8fa | #15171e | Sidebar and hover background |
| `--color-border` | #e5e7ed | #303443 | Dividers |
| `--color-text-primary` | #171b26 | #f5f6fb | Titles, values |
| `--color-text-secondary` | #52596b | #c3c6d3 | Labels |
| `--color-text-tertiary` | #687083 | #a0a6bc | Hints and metadata |
| `--color-accent` | #4252d9 | #a6b0ff | Primary action, links, focus |
| `--color-accent-soft` | #e9edff | #293056 | Selected navigation |
| `--published` | #16835d | #55c99e | Published state |

Pair the accent with `--color-accent-contrast` for filled controls. Keep the state label visible alongside color. Reserve amber for warnings and unsaved changes, terracotta for destructive actions.

## Layout and interactions

- Use local Inter throughout. Give each page one heading and keep related actions near it. Use dividers to separate sections within a form.
- Render primary navigation in `_navigation.twig` before JavaScript loads. Keep plugin links in the navigation source so section tabs and the keyboard finder can discover them. The sidebar collapses to icons on desktop and opens over the workspace on small screens.
- Use the shared `icon` macro for navigation. Label icon-only controls and keep keyboard focus visible. The page finder opens with ⌘ K or Ctrl K and closes with Escape.
- Use `.order-switch` for mutually exclusive views. Set `aria-pressed` on buttons or `aria-current` on links. Hide bulk media actions until a selection exists.
- For settings, SEO and privacy, use one form per page. Each direct child with `data-settings-panel` needs a stable key and an accessible name or heading. Keep hidden panels mounted for submission and validation. Search headings and field labels without exposing saved values.
- Keep save actions visible above the viewport edge. Allow enough bottom padding to reach the last field. Check the compact sidebar, mobile keyboard, dark mode and AJAX navigation when editing a form.
