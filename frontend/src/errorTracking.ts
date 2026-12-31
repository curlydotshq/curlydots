import { init } from "@sentry/vue"
import type { App } from "vue"

import scrub from "./errorEventScrubber"

/**
 * Report errors to Sentry or GlitchTip. Off without a DSN.
 */
const startErrorTracking = (app: App): void => {
  const dsn = import.meta.env.VITE_SENTRY_DSN
  if (!dsn) {
    return
  }

  init({
    app,
    dsn,
    release: import.meta.env.VITE_APP_RELEASE,
    environment: import.meta.env.MODE,
    // Component props can hold customer texts
    attachProps: false,
    integrations: (defaults) => defaults.filter(({ name }) => name !== "BrowserSession"),
    ignoreErrors: [/ResizeObserver loop/u],
    // Clicks and console output can hold customer texts too
    beforeBreadcrumb: (breadcrumb) =>
      ["navigation", "fetch", "xhr"].includes(breadcrumb.category ?? "") ? breadcrumb : null,
    beforeSend: (event) => scrub(event),
  })
}

export default startErrorTracking
