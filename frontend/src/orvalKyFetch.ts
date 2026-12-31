// eslint-disable
import type { Options } from "ky"

import api from "./api"

const parseBody = async <T>(response: Response): Promise<T> => {
  const contentType = response.headers.get("content-type") ?? ""

  if (
    [
      204,
      205,
      304,
    ].includes(response.status) ||
    response.body === null
  ) {
    return {} as T
  }

  if (contentType.includes("application/json")) {
    const text = await response.text()
    if (text.length === 0) {
      return {} as T
    }

    return JSON.parse(text) as T
  }

  if (contentType.includes("application/pdf")) {
    return (await response.blob()) as T
  }

  return (await response.text()) as unknown as T
}

export const orvalKyFetch = async <T>(url: string, options: RequestInit): Promise<T> => {
  const parsedUrl = url.startsWith("http://") || url.startsWith("https://") ? new URL(url) : undefined
  const withoutBaseUrl = parsedUrl ? parsedUrl.pathname + parsedUrl.search : url
  const normalizedUrl = withoutBaseUrl.startsWith("/") ? withoutBaseUrl.slice(1) : withoutBaseUrl

  const hasBody = options.body !== undefined && options.body !== null
  const isJsonStringBody = typeof options.body === "string"
  const hasContentTypeHeader =
    options.headers instanceof Headers
      ? options.headers.has("content-type")
      : typeof options.headers === "object" && options.headers !== null
        ? Object.keys(options.headers).some((key) => key.toLowerCase() === "content-type")
        : false

  const headers =
    hasBody && isJsonStringBody && !hasContentTypeHeader
      ? {
          "content-type": "application/json",
          ...options.headers,
        }
      : options.headers

  const response = await api(normalizedUrl, {
    ...(options as Options),
    headers,
  })

  return await parseBody<T>(response)
}
