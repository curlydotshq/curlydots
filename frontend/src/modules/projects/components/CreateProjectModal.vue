<template>
  <Dialog
    :visible="props.visible"
    modal
    header="Create Project"
    :style="{ width: 'min(42rem, 95vw)' }"
    @update:visible="emit('update:visible', $event)"
  >
    <form @submit.prevent="handleSubmit">
      <ol class="steps">
        <li :aria-current="step === 1 ? 'step' : undefined">1. Basics &amp; Languages</li>
        <li :aria-current="step === 2 ? 'step' : undefined">2. Rules &amp; Output</li>
      </ol>
      <Message v-if="errorMessage" severity="error" :closable="false" class="error-message">
        {{ errorMessage }}
      </Message>

      <div v-if="step === 1" class="field">
        <label for="project-name">Project Name</label>
        <InputText id="project-name" v-model="name" placeholder="Enter project name" class="w-full" autofocus />
        <small v-if="nameError" class="error-text">{{
                    nameError
        }}</small>
      </div>

      <ProjectSettingsForm
        v-model="settings"
        :active-section="step === 1 ? 'languages' : 'rules-output'"
        :errors="settingsErrors"
        form-mode="create"
        :show-cdn-output-transformer="false"
      />

      <div class="dialog-footer">
        <Button v-if="step === 2" type="button" label="Back" severity="secondary" :disabled="isSubmitting" @click="step = 1" />
        <Button v-else type="button" label="Cancel" severity="secondary" text @click="closeModal" />
        <Button
          type="submit"
          :label="step === 1 ? 'Next' : 'Create project'"
          :loading="isSubmitting"
          :disabled="isSubmitting"
        />
      </div>
    </form>
  </Dialog>
</template>

<script setup lang="ts">
import { useToast } from "primevue/usetoast"
import type { SettingsErrors } from "../logic/settings/sections"
import { validateSettings, fieldErrors } from "../logic/settings/sections"
import { isApiError } from "../../../api"
import { ref, watch } from "vue";
import Dialog from "primevue/dialog";
import InputText from "primevue/inputtext";
import Button from "primevue/button";
import Message from "primevue/message";
import ProjectSettingsForm from "./ProjectSettingsForm.vue";
import { PROJECT_SETTINGS_MODES } from "../constants";
import useProjectsStore from "../stores/projects";
import type { ProjectSettings } from "../types";

interface Props {
    visible: boolean;
    teamSlug: string;
}

interface Emits {
    (event: "update:visible", value: boolean): void;
    (event: "created", projectSlug: string): void;
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const step = ref(1);
const toast = useToast();
const projectsStore = useProjectsStore();

const name = ref("");
const isSubmitting = ref(false);
const errorMessage = ref<string | undefined>(undefined);
const nameError = ref<string | undefined>(undefined);

const emptySettings = (): ProjectSettings => ({
    mode: PROJECT_SETTINGS_MODES.Cdn,
    default_language: "",
    translated_languages: [],
    target_language_rules: {},
    translation_rules: "",
    translation_context: "",
    cdn_output_format: "json",
    cdn_output_transformer: "",
    github_repository: "",
    github_base_branch: "",
    automatic_pr_creation: "never",
    github_access_token: "",
    github_webhook_secret: "",
    cli_translations_dir: "translations",
    cli_parser_file: "",
    cli_extensions: "",
    pr_output_transformer: "",
});

const settings = ref<ProjectSettings>(emptySettings());
const settingsErrors = ref<SettingsErrors>({});

// Reset form when dialog opens/closes
watch(
    () => props.visible,
    (visible) => {
        if (visible) {
            step.value = 1;
            name.value = "";
            errorMessage.value = undefined;
            nameError.value = undefined;
            settings.value = emptySettings();
            settingsErrors.value = {};
        }
    },
);

const closeModal = () => {
    emit("update:visible", false);
};

const handleSubmit = async () => {
    const trimmedName = name.value.trim();
    nameError.value = trimmedName ? undefined : "Project name is required.";
    errorMessage.value = undefined;
    const errors = validateSettings(settings.value);
    const { default_language, translated_languages } = errors;
    if (nameError.value || default_language || translated_languages) {
        step.value = 1;
        settingsErrors.value = { default_language, translated_languages };
        return;
    }
    settingsErrors.value = {};
    if (step.value === 1) {
        step.value = 2;
        return;
    }
    if (Object.keys(errors).length) {
        settingsErrors.value = errors;
        return;
    }

    isSubmitting.value = true;
    errorMessage.value = undefined;

    try {
        const project = await projectsStore.createProject(
            props.teamSlug,
            trimmedName,
            settings.value,
        );
        toast.add({ severity: "success", summary: "Project created", detail: trimmedName, life: 3500 });
        emit("created", project.slug);
        closeModal();
    } catch (error) {
        if (isApiError(error)) {
            const { response } = error;
            const data = error.data ?? {};

            if (response.status === 422 && data.errors) {
                const { errors } = data;
                nameError.value = errors?.name?.[0];

                settingsErrors.value = fieldErrors(Object.fromEntries(
                    Object.entries(errors).map(([key, messages]) => [key.replace(/^settings\./, ""), messages]),
                ));
                if (nameError.value || settingsErrors.value.default_language || settingsErrors.value.translated_languages) {
                    step.value = 1;
                }

                if (
                    !nameError.value &&
                    Object.keys(settingsErrors.value).length === 0
                ) {
                    errorMessage.value = data.message || "Failed to create project.";
                }
            } else {
                errorMessage.value = data.message || "Failed to create project.";
            }
        } else {
            errorMessage.value = "Failed to create project. Please try again.";
        }
    } finally {
        isSubmitting.value = false;
    }
};
</script>

<style scoped>
.field {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    margin-bottom: 1rem;
}

.field label {
    font-weight: 500;
    font-size: 0.9375rem;
}

.w-full {
    width: 100%;
}

.steps {
    display: flex;
    gap: 1rem;
    padding: 0;
    margin: 0 0 1.5rem;
    list-style: none;
    font-size: 0.9375rem;
    color: var(--p-text-muted-color);
}

.steps li {
    flex: 1;
    padding-bottom: 0.6rem;
    border-bottom: 2px solid var(--p-content-border-color);
}

.steps [aria-current] {
    color: var(--p-text-color);
    border-color: currentColor;
    font-weight: 600;
}

.error-message {
    margin-bottom: 1rem;
}

.error-text {
    color: var(--danger);
    font-size: 0.8125rem;
}

.dialog-footer {
    margin-top: 1.5rem;
    display: flex;
    justify-content: flex-end;
    gap: 0.5rem;
}
</style>
