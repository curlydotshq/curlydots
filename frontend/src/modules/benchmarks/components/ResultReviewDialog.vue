<template>
  <Dialog
    :visible="result !== null"
    modal
    :header="result ? `Case ${result.case.external_id}` : 'Case'"
    :style="{ width: '60rem' }"
    :breakpoints="{ '960px': '100vw' }"
    class="review-dialog"
    @update:visible="(visible: boolean) => !visible && emit('close')"
  >
    <div v-if="result" class="review">
      <section class="block">
        <h4>Source · {{ languageName(result.case.source_language) }} → {{ languageName(result.case.target_language) }}</h4>
        <p class="text">{{ result.case.source_text }}</p>
        <div class="tags">
          <Tag :value="result.case.domain" severity="secondary" />
          <Tag :value="result.case.split" severity="secondary" />
          <Tag :value="result.case.formality ? `formality: ${result.case.formality}` : 'formality: not specified'" severity="secondary" />
        </div>
        <p v-if="result.case.instructions" class="muted"><strong>Instructions:</strong> {{ result.case.instructions }}</p>
        <p v-if="result.case.context" class="muted"><strong>Context:</strong> {{ result.case.context }}</p>
        <pre v-if="result.case.code_context" class="code">{{ result.case.code_context }}</pre>
      </section>

      <section class="block">
        <h4>References at run time</h4>
        <ul class="references">
          <li v-for="reference in result.case.references" :key="reference.id">
            {{ reference.text }}
            <span class="muted">({{ reference.status === "human_verified" ? "human-verified" : "awaiting verification" }})</span>
          </li>
        </ul>
        <p class="muted">References are examples. A different translation can still be correct.</p>
      </section>

      <section class="block">
        <h4>Final candidate</h4>
        <p v-if="result.final_translation" class="text candidate">{{ result.final_translation }}</p>
        <Message v-else severity="error" :closable="false" size="small">{{ result.error_message ?? "No candidate was produced." }}</Message>
        <details v-if="result.stages.length > 0" class="stages">
          <summary>Pipeline stages ({{ result.stages.length }})</summary>
          <div v-for="stage in result.stages" :key="stage.index" class="stage">
            <strong>{{ stage.index + 1 }}. {{ stage.role }}</strong>
            <span v-if="!isBlind" class="muted"> {{ stage.provider }} / {{ stage.model }}</span>
            <p v-if="stage.output" class="text">{{ stage.output }}</p>
            <p v-if="stage.notes" class="muted">Notes: {{ stage.notes }}</p>
            <p v-if="stage.error" class="error">{{ stage.error }}</p>
            <span class="muted">
              {{ formatTokens(stage.prompt_tokens) }} base in · {{ formatTokens(stage.completion_tokens) }} base out ·
              {{ formatLatency(stage.latency_ms) }} · {{ formatCost(stage.cost) }}
            </span>
            <p v-if="extraUsageLabel(stage)" class="muted">Also billed: {{ extraUsageLabel(stage) }}</p>
            <p v-if="stage.cost === null && stage.cost_unknown_reason" class="muted">Cost unknown: {{ stage.cost_unknown_reason }}</p>
          </div>
        </details>
      </section>

      <section class="block">
        <h4>
          Model judge
          <Tag :value="verdictLabel(result.judge.verdict)" :severity="verdictSeverity(result.judge.verdict)" />
          <span class="muted">provisional</span>
        </h4>
        <Message v-if="result.failure_stage === 'judge'" severity="warn" :closable="false" size="small">
          {{ result.error_message }} This case counts as not judged, never as accepted.
        </Message>
        <p v-if="result.judge.rationale" class="muted">{{ result.judge.rationale }}</p>
        <ul v-if="result.judge.errors.length > 0" class="judge-errors">
          <li v-for="(judgeError, index) in result.judge.errors" :key="index">
            <Tag :value="judgeError.severity" :severity="judgeError.severity === 'minor' ? 'info' : judgeError.severity === 'major' ? 'warn' : 'danger'" />
            <strong>{{ errorCategoryLabel(judgeError.category) }}</strong>
            <span v-if="judgeError.source === 'deterministic'" class="muted">(automatic check)</span>
            <span v-if="judgeError.span" class="span">“{{ judgeError.span }}”</span>
            <div class="muted">{{ judgeError.explanation }}</div>
          </li>
        </ul>
        <p v-if="result.judge.usage" class="muted">
          Judge usage: {{ formatTokens(result.judge.usage.prompt_tokens) }} base in ·
          {{ formatTokens(result.judge.usage.completion_tokens) }} base out · {{ formatCost(result.usage.judge_cost) }}
          <template v-if="extraUsageLabel(result.judge.usage)"> · also billed: {{ extraUsageLabel(result.judge.usage) }}</template>
        </p>
        <p v-if="result.usage.judge_cost === null && result.judge.cost_unknown_reason" class="muted">
          Judge cost unknown: {{ result.judge.cost_unknown_reason }}
        </p>
      </section>

      <section v-if="result.human_reviews.length > 0" class="block">
        <h4>Review history</h4>
        <ol class="history">
          <li v-for="review in result.human_reviews" :key="review.id">
            <Tag :value="verdictLabel(review.decision)" :severity="verdictSeverity(review.decision)" />
            <span v-if="review.preference_only" class="muted">preference only, not a defect</span>
            <span class="muted">{{ review.reviewer_name ?? "Unknown" }} · {{ formatDateTime(review.created_at) }}</span>
            <div v-if="review.notes">{{ review.notes }}</div>
            <div v-if="review.approved_reference" class="muted">
              Approved as reference (dataset v{{ review.approved_reference.dataset_version }}): {{ review.approved_reference.text }}
            </div>
          </li>
        </ol>
      </section>

      <section v-if="result.final_translation" class="block form">
        <h4>Your review</h4>
        <ReviewDecisionPicker v-model="draft.decision" />
        <div class="checkbox">
          <Checkbox v-model="draft.preferenceOnly" binary input-id="review-preference" :disabled="!canMarkPreferenceOnly(draft)" />
          <label for="review-preference">I only prefer different wording (aesthetic preference, not a defect)</label>
        </div>
        <Textarea v-model="draft.notes" rows="2" placeholder="Notes (optional)" maxlength="4000" aria-label="Review notes" />
        <div class="checkbox">
          <Checkbox v-model="draft.approveReference" binary input-id="review-approve" :disabled="!canApproveReference(draft, result)" />
          <label for="review-approve">Add as approved reference to the live dataset (bumps its version; this run stays unchanged)</label>
        </div>
        <Textarea
          v-if="draft.approveReference"
          v-model="draft.referenceText"
          rows="2"
          aria-label="Reference text"
          placeholder="Candidate or corrected translation"
        />
        <small v-if="!result.case_still_exists" class="muted">The source case was removed from the dataset, so no reference can be approved.</small>
        <Message v-if="errorMessage" severity="error" :closable="false" size="small">{{ errorMessage }}</Message>
      </section>
    </div>

    <template #footer>
      <div class="review-footer">
        <small v-if="result?.final_translation && draft.decision === null" id="review-save-hint" class="save-hint">
          Choose a rating to save
        </small>
        <Button label="Close" severity="secondary" text @click="emit('close')" />
        <Button
          v-if="result?.final_translation"
          label="Save review"
          :loading="isSaving"
          :disabled="draft.decision === null"
          :aria-describedby="draft.decision === null ? 'review-save-hint' : undefined"
          @click="handleSave"
        />
      </div>
    </template>
  </Dialog>
</template>

<script setup lang="ts">
import { ref, watch } from "vue";
import Button from "primevue/button";
import Checkbox from "primevue/checkbox";
import Dialog from "primevue/dialog";
import Message from "primevue/message";
import Tag from "primevue/tag";
import Textarea from "primevue/textarea";
import ReviewDecisionPicker from "./ReviewDecisionPicker.vue";
import { storeReview } from "../api/benchmarks";
import { readApiError } from "../logic/apiErrors";
import { createActionSession } from "../logic/caseReferenceEditor";
import {
    errorCategoryLabel,
    extraUsageLabel,
    formatCost,
    formatDateTime,
    formatLatency,
    formatTokens,
    languageName,
    verdictLabel,
    verdictSeverity,
} from "../logic/format";
import {
    canApproveReference,
    canMarkPreferenceOnly,
    emptyReviewDraft,
    normalizeReviewDraft,
    reviewPayload,
} from "../logic/reviewDraft";
import type { ReviewDraft } from "../logic/reviewDraft";
import type { BenchmarkResult } from "../types";

interface Props {
    result: BenchmarkResult | null;
    teamSlug: string;
    runId: string | null;
    isBlind: boolean;
}

interface Emits {
    (event: "close" | "changed"): void;
    (event: "reviewed", result: BenchmarkResult, message: string): void;
}

const props = defineProps<Props>();
const emit = defineEmits<Emits>();

const draft = ref<ReviewDraft>(emptyReviewDraft(null));
const isSaving = ref(false);
const errorMessage = ref<string | null>(null);
const session = createActionSession();

watch(
    () => `${props.teamSlug}|${props.runId ?? ""}|${props.result?.id ?? ""}`,
    () => {
        session.invalidate();
        draft.value = emptyReviewDraft(props.result);
        errorMessage.value = null;
        isSaving.value = false;
    },
    { immediate: true },
);

watch(
    () => draft.value.decision,
    () => {
        draft.value = normalizeReviewDraft(draft.value, props.result);
    },
);

const handleSave = async (): Promise<void> => {
    const payload = reviewPayload(draft.value, props.result);
    if (!payload || !props.result || !props.runId) {
        return;
    }

    const token = session.begin();
    const { runId, teamSlug } = props;
    isSaving.value = true;
    errorMessage.value = null;

    try {
        const response = await storeReview({ teamSlug, runId, resultId: props.result.id, payload });
        if (teamSlug === props.teamSlug && runId === props.runId) {
            emit("reviewed", response.data, response.message ?? "Review saved.");
        } else {
            emit("changed");
        }
        if (session.isCurrent(token)) {
            draft.value = emptyReviewDraft(response.data);
        }
    } catch (error) {
        const details = await readApiError(error, "Failed to save the review.");
        if (session.isCurrent(token)) {
            errorMessage.value = details.message;
        }
    } finally {
        if (session.isCurrent(token)) {
            isSaving.value = false;
        }
    }
};
</script>

<style scoped>
.review {
    display: flex;
    flex-direction: column;
    gap: 1rem;
}

.block {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    padding-bottom: 1rem;
    border-bottom: 1px solid var(--p-content-border-color);
}

.block h4 {
    margin: 0;
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.9375rem;
}

.text {
    margin: 0;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.candidate {
    padding: 0.5rem 0.75rem;
    border-left: 3px solid var(--p-primary-color);
}

.muted {
    color: var(--p-text-muted-color);
    font-size: 0.9375rem;
    margin: 0;
}

.error {
    color: var(--danger);
    margin: 0;
}

.code {
    margin: 0;
    padding: 0.5rem;
    border-radius: var(--p-content-border-radius);
    background: var(--p-surface-900);
    font-size: 0.875rem;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.tags {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
}

.references,
.judge-errors,
.history {
    margin: 0;
    padding-left: 1.25rem;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
}

.judge-errors li,
.history li {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 0.4rem;
}

.judge-errors li > div,
.history li > div {
    flex-basis: 100%;
}

.span {
    font-style: italic;
}

.stages summary {
    cursor: pointer;
    color: var(--p-text-muted-color);
}

.stage {
    margin-top: 0.5rem;
    padding-left: 0.75rem;
    border-left: 2px solid var(--p-content-border-color);
}

.form .checkbox {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.9375rem;
}

.review-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: flex-end;
    gap: 0.5rem;
    width: 100%;
}

.save-hint {
    margin-right: auto;
    color: var(--p-text-muted-color);
}

:global(.review-dialog .p-dialog-content) {
    min-height: 0;
}

:global(.review-dialog .p-dialog-footer) {
    flex-shrink: 0;
    background: var(--p-dialog-background);
    border-top: 1px solid var(--p-content-border-color);
    padding-top: 0.75rem;
}

@media (max-width: 767px) {
    :global(.p-dialog.review-dialog) {
        width: 100vw !important;
        max-width: 100vw;
        height: 100dvh;
        max-height: 100dvh;
        margin: 0;
        border-radius: 0;
    }
}
</style>
