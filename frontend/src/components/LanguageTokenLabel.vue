<template>
  <span class="language-token-label">{{ label }}</span>
</template>

<script setup lang="ts">
import { computed } from "vue"
import { languageDisplayName, parseLanguageToken } from "../modules/projects/languageTokens"

interface Props {
  token: string
  fallback?: string
  includeFormality?: boolean
  languageNames?: Record<string, string>
}

const props = withDefaults(defineProps<Props>(), {
  fallback: "",
  includeFormality: true,
  languageNames: () => ({}),
})

const label = computed((): string => {
  if (props.token.trim() === "") {
    return props.fallback
  }

  const parsed = parseLanguageToken(props.token)
  if (parsed) {
    return languageDisplayName(
      props.token,
      props.languageNames,
      props.includeFormality,
    )
  }

  return props.fallback !== "" ? props.fallback : props.token
})
</script>

<style scoped>
.language-token-label {
  display: inline-block;
}
</style>
