const isVaultOrigin = (value: unknown): value is string => {
  if (typeof value !== "string") {
    return false
  }
  try {
    const url = new URL(value)
    return url.protocol === "https:" && url.origin === value && !url.hostname.includes("*")
  } catch {
    return false
  }
}

const trustedMessage = (event: { origin: string; source: unknown }, source: object | null, origin: string): boolean =>
  source !== null && event.source === source && isVaultOrigin(origin) && event.origin === origin

export { isVaultOrigin, trustedMessage }
