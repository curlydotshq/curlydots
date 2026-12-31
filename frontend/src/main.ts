import "./style.css"
import { VueQueryPlugin } from "@tanstack/vue-query"
import { createPinia } from "pinia"
import ToastService from "primevue/toastservice"
import PrimeVue from "primevue/config"
import { createApp } from "vue"
import { startViewTransition, ViewTransitionsPlugin as viewTransitionsPlugin } from "vue-view-transitions"

import startAnalytics from "./analytics"
import App from "./App.vue"
import startErrorTracking from "./errorTracking"
import queryClient from "./queryClient"
import router from "./router"
import theme from "./theme"

const pinia = createPinia()

const app = createApp(App)

startErrorTracking(app)
startAnalytics(router)

app.use(router)
app.use(pinia)
app.use(viewTransitionsPlugin())
router.beforeResolve(async (to, from) => {
  if (document.hidden || to.path === from.path) {
    return
  }
  const viewTransition = startViewTransition()
  await viewTransition.captured
})

app.use(PrimeVue, {
  theme: {
    preset: theme,
    options: {
      darkModeSelector: ".my-app-dark",
    },
  },
})
app.use(ToastService)
app.use(VueQueryPlugin, { queryClient })
app.mount("#app")
