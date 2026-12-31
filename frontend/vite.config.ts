import vue from "@vitejs/plugin-vue"
import { defineConfig, loadEnv } from "vite"
import { isVaultOrigin } from "./src/modules/teams/logic/vaultOrigin.ts"

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd())
  if (env.VITE_VAULT_PUBLIC_KEY && !isVaultOrigin(env.VITE_VAULT_INPUT_ORIGIN)) {
    throw new Error("Pinned builds require VITE_VAULT_INPUT_ORIGIN set to the separate HTTPS vault origin.")
  }
  return { plugins: [vue()] }
})
