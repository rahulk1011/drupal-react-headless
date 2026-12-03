# react-headless

React 19 + TypeScript + Vite SPA, embedded inside the `react_theme` Drupal
theme. See the [repository root README](../../../../../../README.md) for
the overall architecture, API endpoints, and setup instructions.

## Local commands

```bash
npm install
npm run dev
npm run build
npm run lint
# For Windows & WSL Setup
# URL: https://drupal-react-headless.ddev.site:5174/
# ddev exec -d /var/www/html/web/themes/custom/react_theme/react-headless rm -rf node_modules
# ddev exec -d /var/www/html/web/themes/custom/react_theme/react-headless npm install
# ddev exec -d /var/www/html/web/themes/custom/react_theme/react-headless npm run dev
```

## Structure

- `src/api/client.js` — the single Axios client for all Drupal REST calls
  (auth, topics, tasks). Handles CSRF token attachment and error unwrapping.
- `src/hooks/useAuth.jsx` — auth context; bootstraps from
  `window.drupalSettings.reactApp.currentUser` when embedded in Drupal, or
  from a fresh login otherwise.
- `src/pages/`, `src/components/` — routed pages and the widgets they use.
