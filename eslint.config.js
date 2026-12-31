import js from "@eslint/js"

const nodeGlobals = {
  clearTimeout: "readonly",
  console: "readonly",
  process: "readonly",
  require: "readonly",
  setTimeout: "readonly",
}

export default [
  {
    ignores: [
      "**/node_modules/**",
      "**/vendor/**",
      "**/frontend/**",
      "**/public/**",
      "**/storage/**",
      "**/bootstrap/cache/**",
      "**/*.blade.php",
      "resources/api/**",
    ],
  },
  js.configs.recommended,
  {
    files: ["**/*.{js,cjs,mjs}"],
    languageOptions: {
      globals: nodeGlobals,
    },
    rules: {
      "no-unused-vars": ["error", { argsIgnorePattern: "^_" }],
    },
  },
]
