<template>
  <div class="field">
    <label :id="resolvedLabelId">{{ label }}</label>

    <small class="hint-text">
      {{ hintLineOne }}
    </small>

    <div
      ref="editorHost"
      class="editor-host"
      :class="{ 'editor-host--invalid': !!error }"
      role="textbox"
      aria-multiline="true"
      :aria-labelledby="resolvedLabelId"
    />

    <small class="hint-text">
      {{ hintLineTwo }}
    </small>

    <small v-if="error" class="error-text">
      {{ error }}
    </small>
  </div>
</template>

<script setup lang="ts">
import loader from "@monaco-editor/loader"
import type { IDisposable, editor as MonacoEditor } from "monaco-editor"
import { onBeforeUnmount, onMounted, ref, watch } from "vue"

interface Props {
  modelValue: string
  error?: string
  label?: string
  labelId?: string
  hintLineOne?: string
  hintLineTwo?: string
}

type Emits = (event: "update:modelValue", value: string) => void;

const props = defineProps<Props>()
const emit = defineEmits<Emits>()

const resolvedLabelId = props.labelId ?? "cdn-output-transformer-label"
const label = props.label ?? "CDN Output Transformer (TypeScript)"
const hintLineOne = props.hintLineOne ??
  "Define function getOutputFiles(translationData, outputLanguage) and return { filename, content }[]."
const hintLineTwo = props.hintLineTwo ??
  "Example: function getOutputFiles(translationData, outputLanguage) { ... }"

const editorHost = ref<HTMLElement | null>(null)

let editor: MonacoEditor.IStandaloneCodeEditor | null = null
let isSyncingFromModel = false
let changeListener: IDisposable | null = null

const configureMonacoWorkers = async (): Promise<void> => {
  const globalScope = globalThis as typeof globalThis & {
    MonacoEnvironment?: {
      getWorker: (moduleId: string, label: string) => Worker
    }
  }

  if (globalScope.MonacoEnvironment?.getWorker) {
    return
  }

  const [{ default: EditorWorker }, { default: TsWorker }] = await Promise.all([
    import("monaco-editor/editor/editor.worker.js?worker"),
    import("monaco-editor/language/typescript/ts.worker.js?worker"),
  ])

  globalScope.MonacoEnvironment = {
    getWorker(_moduleId: string, label: string): Worker {
      if (label === "typescript" || label === "javascript") {
        return new TsWorker()
      }

      return new EditorWorker()
    },
  }
}

const initializeEditor = async (): Promise<void> => {
  if (editorHost.value === null || editor !== null) {
    return
  }

  await configureMonacoWorkers()
  const monaco = await import("monaco-editor")
  loader.config({ monaco })
  const monacoApi = await loader.init()

  if (!editorHost.value) {return}

  const createdEditor = monacoApi.editor.create(editorHost.value, {
    value: props.modelValue,
    ariaLabel: "Custom Output Transformer (TypeScript)",
    language: "typescript",
    theme: "vs-dark",
    automaticLayout: true,
    minimap: { enabled: false },
    fontSize: 13,
    lineNumbers: "on",
    lineNumbersMinChars: 3,
    scrollbar: {
      verticalScrollbarSize: 8,
      horizontalScrollbarSize: 8,
    },
    padding: { top: 10, bottom: 10 },
    tabSize: 2,
    wordWrap: "on",
  })

  editor = createdEditor

  changeListener = createdEditor.onDidChangeModelContent((): void => {
    if (editor === null || isSyncingFromModel) {
      return
    }

    emit("update:modelValue", editor.getValue())
  })
}

watch(
  () => props.modelValue,
  (nextValue) => {
    if (editor === null) {
      return
    }

    if (editor.getValue() === nextValue) {
      return
    }

    isSyncingFromModel = true
    editor.setValue(nextValue)
    isSyncingFromModel = false
  },
)

onMounted(() => {
  void initializeEditor()
})

onBeforeUnmount(() => {
  if (changeListener !== null) {
    changeListener.dispose()
    changeListener = null
  }

  if (editor !== null) {
    editor.dispose()
    editor = null
  }
})
</script>

<style scoped>
.field {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.field label {
  font-size: 0.9375rem;
  font-weight: 500;
}

.hint-text {
  overflow-wrap: anywhere;
  color: var(--p-text-muted-color);
  line-height: 1.6;
  font-size: 0.8125rem;
}

.hint-text code {
  background: var(--p-content-hover-background);
  border-radius: var(--p-content-border-radius);
  font-family: var(--font-mono);
  font-size: 0.8125rem;
  padding: 0.1rem 0.3rem;
}

.editor-host {
  border: 1px solid var(--p-content-border-color);
  border-radius: var(--p-content-border-radius);
  height: clamp(22rem, 50vh, 38rem);
  overflow: hidden;
}

.editor-host--invalid {
  border-color: var(--danger);
}

.error-text {
  color: var(--danger);
  font-size: 0.8125rem;
}
</style>
