<template>
  <EmptyState
    compact
    illustration="keys"
    title="Set up CurlyDots in your app"
    description="Paste this prompt into your coding agent. It sets up CurlyDots and uploads your first texts."
  >
    <div class="first-upload">
      <pre class="prompt" tabindex="0" role="region" aria-label="Prompt for your coding agent">{{ upload.prompt }}</pre>
      <div class="actions">
        <Button
          label="Copy prompt"
          :icon="copied?.text === upload.prompt && copied.ok ? 'pi pi-check' : 'pi pi-copy'"
          @click="copy(upload.prompt)"
        />
        <Button label="Show uploaded texts" icon="pi pi-refresh" severity="secondary" @click="refresh" />
        <span class="muted" role="status">{{ copied?.text === upload.prompt ? copied.message : (error ?? "") }}</span>
      </div>
      <details>
        <summary>Set up yourself</summary>
        <p class="muted">Open a terminal in your app’s folder and run these commands. You need Node.js.</p>
        <ol class="steps">
          <li v-for="step in steps" :key="step.title">
            <div class="step-title">
              <h4>{{ step.title }}</h4>
              <span class="muted" role="status">{{ copied?.text === step.command ? copied.message : "" }}</span>
            </div>
            <div class="command">
              <code><template v-for="part in step.command.split(' ')" :key="part"><span>{{ part }}</span>{{ " " }}</template></code>
              <Button
                :icon="copied?.text === step.command && copied.ok ? 'pi pi-check' : 'pi pi-copy'"
                :aria-label="`Copy command: ${step.title}`"
                severity="secondary"
                text
                size="small"
                @click="copy(step.command)"
              />
            </div>
            <p v-if="step.note" class="muted">{{ step.note }}</p>
          </li>
        </ol>
        <p class="muted">
          Not one JSON file per language? Replace <code>--parser json</code> with
          <a href="https://docs.curlydots.com/cli/parsers/" target="_blank" rel="noopener">the option for your format ↗</a>
        </p>
      </details>
    </div>
  </EmptyState>
</template>

<script setup lang="ts">
import type { Project } from "../types"
import EmptyState from "../../../components/EmptyState.vue"
import firstUpload from "../logic/firstUpload"
import Button from "primevue/button"
import { computed, onMounted, onUnmounted, ref } from "vue"

const props = defineProps<{ project: Project; error: string | null }>()
const emit = defineEmits<{ refresh: [] }>()

// People upload from a terminal or agent, so look for their texts when they come back.
const refresh = (): void => emit("refresh")
onMounted(() => globalThis.addEventListener("focus", refresh))
onUnmounted(() => globalThis.removeEventListener("focus", refresh))

const upload = computed(() => firstUpload(props.project.id, props.project.default_language))
const steps = computed(() => {
  const { file, install, login, push } = upload.value
  return [
    { title: "Install the CurlyDots CLI", command: install, note: "" },
    { title: "Sign in", command: login, note: "Your browser opens. Choose this project’s team and select Approve." },
    {
      title: "Upload your texts",
      command: push,
      note: `This uploads ${file}. If your file is in another folder, change src/locales. Already have target-language translations? Replace "push" with "initial-import" for your first upload to import them, build a glossary, and check them for issues.`,
    },
  ]
})

const copied = ref<{ text: string; message: string; ok: boolean }>()
let timer: ReturnType<typeof setTimeout> | undefined
onUnmounted(() => clearTimeout(timer))

const copy = async (text: string): Promise<void> => {
  clearTimeout(timer)
  try {
    await navigator.clipboard.writeText(text)
    copied.value = { text, message: "Copied", ok: true }
  } catch {
    copied.value = { text, message: "Copy failed", ok: false }
  }
  timer = setTimeout(() => {
    copied.value = undefined
  }, 2000)
}
</script>

<style scoped>
.first-upload {
  display: grid;
  gap: 1rem;
  width: min(44rem, 100%);
  margin-top: 0.75rem;
  text-align: left;
}

.first-upload p {
  margin: 0;
}

.muted {
  color: var(--p-text-muted-color);
}

.prompt,
.command {
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  background: var(--p-surface-900);
  font-size: 0.875rem;
}

.prompt {
  max-height: 20rem;
  margin: 0;
  padding: 0.875rem;
  overflow: auto;
  line-height: 1.5;
  white-space: pre-wrap;
}

.actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.5rem;
}

details {
  margin-top: 0.5rem;
  padding-top: 1rem;
  border-top: 1px solid var(--p-content-border-color);
}

summary {
  width: fit-content;
  cursor: pointer;
}

details > p {
  padding-top: 0.75rem;
}

.steps {
  display: grid;
  gap: 1.5rem;
  margin: 1.25rem 0 0.5rem;
  padding: 0;
  list-style: none;
  counter-reset: step;
}

.steps li {
  min-width: 0;
  counter-increment: step;
}

.step-title {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
}

.step-title h4 {
  margin: 0;
  font-size: 0.9375rem;
  font-weight: 500;
}

.step-title h4::before {
  content: counter(step) ". ";
}

.command {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  margin-block: 0.5rem;
  padding: 0.375rem 0.375rem 0.375rem 0.875rem;
}

.command code {
  flex: 1;
  min-width: 0;
  padding-block: 0.375rem;
}

/* Lines break between options, never inside one. */
.command code span {
  white-space: nowrap;
}

a {
  color: var(--p-text-color);
  text-decoration: underline;
}
</style>
