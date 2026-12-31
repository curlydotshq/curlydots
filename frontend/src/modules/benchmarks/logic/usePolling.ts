import { onBeforeUnmount, watch } from "vue"
import type { WatchSource } from "vue"

/**
 * Polls only while `isActive` is true (e.g. a run is pending or running) and stops
 * automatically on unmount. Each tick awaits the previous request before scheduling.
 */
const usePolling = (isActive: WatchSource<boolean>, tick: () => Promise<void>, intervalMs = 4000) => {
  let timer: ReturnType<typeof setTimeout> | null = null
  let stopped = false

  const clear = (): void => {
    if (timer) {
      clearTimeout(timer)
      timer = null
    }
  }

  const schedule = (): void => {
    clear()
    if (stopped) {
      return
    }

    timer = setTimeout(async () => {
      timer = null
      try {
        await tick()
      } finally {
        if (!stopped && timer === null) {
          schedule()
        }
      }
    }, intervalMs)
  }

  const stopWatching = watch(
    isActive,
    (active) => {
      if (active) {
        stopped = false
        schedule()
        return
      }

      stopped = true
      clear()
    },
    { immediate: true },
  )

  const stop = (): void => {
    stopped = true
    clear()
  }

  onBeforeUnmount(() => {
    stopWatching()
    stop()
  })

  return { stop }
}

export default usePolling
