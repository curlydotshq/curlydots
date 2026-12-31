import type { Router } from "vue-router"

type Command = [string, ...unknown[]]

declare global {
  var _paq: Command[] | undefined
}

const push = (...commands: Command[]): void => {
  globalThis._paq?.push(...commands)
}

/**
 * Count page views in Matomo, without cookies. Off without an address and a site ID.
 * Pages are reported by their route pattern, such as /t/:teamSlug/billing, so team and
 * project names and tokens in links never reach Matomo.
 */
const startAnalytics = (router: Router): void => {
  const siteId = import.meta.env.VITE_MATOMO_APP_SITE_ID
  const address = import.meta.env.VITE_MATOMO_URL
  if (!siteId || !address) {
    return
  }
  const matomoUrl = `${address.replace(/\/$/u, "")}/`

  globalThis._paq = []
  push(
    ["disableCookies"],
    ["disableBrowserFeatureDetection"],
    ["setDoNotTrack", true],
    ["setTrackerUrl", `${matomoUrl}matomo.php`],
    ["setSiteId", siteId],
    ["setReferrerUrl", document.referrer.replace(/[?#].*$/u, "")],
  )

  router.afterEach((to, from, failure) => {
    const pattern = to.matched.at(-1)?.path
    if (failure || !pattern || (from.matched.length > 0 && from.path === to.path)) {
      return
    }
    const url = globalThis.location.origin + pattern
    push(["setCustomUrl", url], ["setDocumentTitle", String(to.name ?? pattern)], ["trackPageView"])
    push(["setReferrerUrl", url])
  })

  const script = document.createElement("script")
  script.async = true
  script.src = `${matomoUrl}matomo.js`
  document.head.append(script)
}

/**
 * Count a step on the way from sign-up to a paid plan.
 */
const trackStep = (
  step: "Signed up with email" | "Created project" | "Opened plan checkout" | "Opened credit checkout",
): void => {
  push(["trackEvent", "Funnel", step])
}

export { trackStep }
export default startAnalytics
