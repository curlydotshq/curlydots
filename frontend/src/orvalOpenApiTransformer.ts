/**
 * There is so much stuff in this file, because php artisan type:generate produces schema keys with slashes and backslashes
 * that cause issues with Orval's TypeScript generation. This transformer sanitizes the schema keys and updates all references.
 */
import type { OpenAPIObject } from "openapi3-ts/oas30"

type AnyObject = Record<string, unknown>

const isObject = (value: unknown): value is AnyObject =>
  typeof value === "object" && value !== null && !Array.isArray(value)

const sanitizeSchemaKey = (key: string): string => {
  const sanitized = key
    .replace(/\\/g, "_")
    .replace(/\//g, "_")
    .replace(/[^a-zA-Z0-9_]+/g, "_")
    .replace(/_+/g, "_")
    .replace(/^_+/, "")
    .replace(/_+$/, "")

  return sanitized.length > 0 ? sanitized : "Schema"
}

const rewriteRefs = (value: unknown, schemaKeyMap: Map<string, string>): unknown => {
  if (Array.isArray(value)) {
    return value.map((item) => rewriteRefs(item, schemaKeyMap))
  }

  if (!isObject(value)) {
    return value
  }

  const output: AnyObject = {}

  for (const [key, child] of Object.entries(value)) {
    if (key === "$ref" && typeof child === "string" && child.startsWith("#/components/schemas/")) {
      const refKey = child.slice("#/components/schemas/".length)

      const mapped =
        schemaKeyMap.get(refKey) ??
        schemaKeyMap.get(refKey.replace(/\//g, "\\")) ??
        schemaKeyMap.get(refKey.replace(/\\/g, "/"))

      output[key] = mapped ? `#/components/schemas/${mapped}` : child
      continue
    }

    output[key] = rewriteRefs(child, schemaKeyMap)
  }

  return output
}

export const orvalOpenApiTransformer = (schema: OpenAPIObject): OpenAPIObject => {
  if (!isObject(schema)) {
    return schema
  }

  const components = isObject(schema.components) ? schema.components : undefined
  const schemas = components && isObject(components.schemas) ? (components.schemas as AnyObject) : undefined

  if (!schemas) {
    return schema
  }

  const schemaKeyMap = new Map<string, string>()
  const newSchemas: AnyObject = {}

  for (const [originalKey, definition] of Object.entries(schemas)) {
    const sanitizedKey = sanitizeSchemaKey(originalKey)
    schemaKeyMap.set(originalKey, sanitizedKey)
    schemaKeyMap.set(originalKey.replace(/\\/g, "/"), sanitizedKey)
    schemaKeyMap.set(originalKey.replace(/\//g, "\\"), sanitizedKey)

    if (newSchemas[sanitizedKey] !== undefined) {
      throw new Error(`Orval OpenAPI transformer: schema key collision for ${sanitizedKey}`)
    }

    // PHP encodes empty property maps as arrays. OpenAPI requires an object.
    newSchemas[sanitizedKey] =
      isObject(definition) && Array.isArray(definition.properties) && definition.properties.length === 0
        ? { ...definition, properties: {} }
        : definition
  }

  const nextSchema = structuredClone(schema)
  for (const [path, item] of Object.entries(nextSchema.paths)) {
    if (!isObject(item)) {
      continue
    }
    for (const [method, operation] of Object.entries(item)) {
      if (!isObject(operation) || !("responses" in operation)) {
        continue
      }
      // Laravel reuses action names and includes injected services as path parameters.
      operation.operationId = `${method} ${path}`
      if (Array.isArray(operation.parameters)) {
        operation.parameters = operation.parameters.filter(
          (parameter: unknown) =>
            !isObject(parameter) || parameter.in !== "path" ||
            (typeof parameter.name === "string" && path.includes(`{${parameter.name}}`)),
        )
      }
    }
  }

  if (!isObject(nextSchema.components)) {
    nextSchema.components = {}
  }

  ;(nextSchema.components as AnyObject).schemas = newSchemas

  return rewriteRefs(nextSchema, schemaKeyMap) as OpenAPIObject
}

export default orvalOpenApiTransformer
