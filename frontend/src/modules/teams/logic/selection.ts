type SelectionKey = "lastTeamSlug" | "lastProjectByTeam"

const readSelection = (key: SelectionKey): string | undefined => {
  try {
    return globalThis.window?.localStorage.getItem(key) ?? undefined
  } catch {
    return undefined
  }
}

const writeSelection = (key: SelectionKey, value?: string): void => {
  if (typeof globalThis.window === "undefined") {
    return
  }
  try {
    if (value) {
      globalThis.window?.localStorage.setItem(key, value)
    } else {
      globalThis.window?.localStorage.removeItem(key)
    }
  } catch {
    // Storage can be disabled. The in-memory selection still works.
  }
}

const readProjects = (): Record<string, string> => {
  try {
    const saved: unknown = JSON.parse(readSelection("lastProjectByTeam") ?? "{}")
    if (saved && typeof saved === "object" && !Array.isArray(saved)) {
      return Object.fromEntries(Object.entries(saved).filter(([, value]) => typeof value === "string"))
    }
  } catch {
    // Ignore malformed preferences.
  }
  return {}
}

const selectedSlug = (
  items: {
    slug: string
  }[],
  ...preferences: (string | null | undefined)[]
) => preferences.find((slug) => items.some((item) => item.slug === slug)) ?? items[0]?.slug

export { readSelection, writeSelection, readProjects, selectedSlug }
