import { ref, onMounted, onUnmounted } from "vue"
import readMediaQueryMatch from "./mediaQueryMatch"

/**
 * Reactive composable for media query matching.
 * @param query - CSS media query string (e.g., '(max-width: 767px)')
 * @returns Reactive ref that updates when media query match changes
 */
const useMediaQuery = (query: string) => {
  const matches = ref(readMediaQueryMatch(query))
  let mediaQuery: MediaQueryList | null

  const updateMatches = (eventOrList: MediaQueryListEvent | MediaQueryList) => {
    matches.value = eventOrList.matches
  }

  onMounted(() => {
    mediaQuery = globalThis.matchMedia(query)
    matches.value = mediaQuery.matches
    mediaQuery.addEventListener("change", updateMatches)
  })

  onUnmounted(() => {
    if (mediaQuery) {
      mediaQuery.removeEventListener("change", updateMatches)
    }
  })

  return matches
}

export default useMediaQuery
