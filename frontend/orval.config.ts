import { defineConfig } from "orval"

import orvalOpenApiTransformer from "./src/orvalOpenApiTransformer"

const toPascalCase = (value: string): string =>
  value
    .replace(/[^a-zA-Z0-9]+/g, " ")
    .trim()
    .split(" ")
    .filter(Boolean)
    .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
    .join("")

export default defineConfig({
  api: {
    input: {
      target: "../resources/api/openapi.json",
      override: {
        transformer: orvalOpenApiTransformer,
      },
    },
    output: {
      client: "fetch",
      mode: "split",
      target: "./src/api/client.ts",
      schemas: "./src/api/model",
      tsconfig: "./tsconfig.node.json",
      baseUrl: {
        getBaseUrlFromSpecification: false,
        baseUrl: "",
      },
      override: {
        operationName: (_operation, route, verb) => {
          const normalizedRoute = route.replace(/\{(?<param>[^}]+)\}/g, " $<param> ").replace(/:/g, " ")

          return `${verb.toLowerCase()}${toPascalCase(normalizedRoute)}`
        },
        fetch: {
          includeHttpResponseReturnType: false,
        },
        mutator: {
          path: "./src/orvalKyFetch.ts",
          name: "orvalKyFetch",
        },
      },
    },
  },
})
