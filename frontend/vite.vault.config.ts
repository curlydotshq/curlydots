import { defineConfig, loadEnv } from "vite"
import { isVaultOrigin } from "./src/modules/teams/logic/vaultOrigin.ts"

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd())
  const parent = env.VITE_VAULT_PARENT_ORIGIN
  if (!env.VITE_VAULT_PUBLIC_KEY || !isVaultOrigin(parent) || !/^[a-z0-9.:[\]-]+$/u.test(new URL(parent).hostname)) {
    throw new Error("Vault input requires VITE_VAULT_PUBLIC_KEY and an HTTPS VITE_VAULT_PARENT_ORIGIN.")
  }
  const headers = {
    "Content-Security-Policy": `default-src 'none'; script-src 'self'; style-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors ${parent}`,
    "Referrer-Policy": "no-referrer",
    "X-Content-Type-Options": "nosniff",
    "X-Amp-Review-Widget": "off",
  }
  return {
    appType: "mpa",
    publicDir: false,
    build: {
      outDir: "dist-vault",
      modulePreload: false,
      rolldownOptions: { input: "vault-input.html" },
    },
    preview: { headers, cors: false },
    server: { headers, cors: false, hmr: false },
    plugins: [
      {
        name: "vault-headers",
        generateBundle() {
          const rules = Object.entries(headers).map(([name, value]) => `  ${name}: ${value}`)
          this.emitFile({ type: "asset", fileName: "_headers", source: `/*\n${rules.join("\n")}\n` })
          const nginxRules = Object.entries(headers).map(([name, value]) => `add_header ${name} "${value}" always;`)
          this.emitFile({ type: "asset", fileName: "vault-headers.conf", source: `${nginxRules.join("\n")}\n` })
        },
      },
    ],
  }
})
