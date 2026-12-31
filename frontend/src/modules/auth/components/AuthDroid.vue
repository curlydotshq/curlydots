<template>
  <div class="droid" aria-hidden="true">
    <img
      :class="{ visible: !active }"
      src="/img/droid/auth-idle.webp"
      alt=""
    />
    <template v-if="!reducedMotion">
      <video
        v-for="reaction in reactions"
        :key="reaction"
        ref="players"
        :data-reaction="reaction"
        :class="{ visible: active === reaction }"
        :autoplay="reaction === 'idle'"
        :loop="reaction === 'idle'"
        muted
        playsinline
        preload="auto"
        poster="/img/droid/auth-idle.webp"
        @ended="finish(reaction)"
        @error="finish(reaction)"
      >
        <!-- Chromium can advertise HEVC support while discarding its alpha layer. -->
        <source v-if="isWebKit" :src="`/img/droid/auth-${reaction}.mov`" type="video/mp4; codecs=hvc1" />
        <source :src="`/img/droid/auth-${reaction}.webm`" type="video/webm" />
      </video>
    </template>
  </div>
</template>

<script setup lang="ts">
import { ref, useTemplateRef, watch } from "vue"
import useMediaQuery from "../../../composables/useMediaQuery"

const props = defineProps<{ waving: boolean; errorCount?: number }>()
const reducedMotion = useMediaQuery("(prefers-reduced-motion: reduce)")
const isWebKit = globalThis.navigator?.vendor === "Apple Computer, Inc."
const reactions = ["idle", "wave", "error"] as const
type Reaction = (typeof reactions)[number]
const players = useTemplateRef<HTMLVideoElement[]>("players")
const active = ref<Reaction | undefined>(reducedMotion.value ? undefined : "idle")
let request = 0

const play = async (reaction: Reaction) => {
  const player = players.value?.find((clip) => clip.dataset.reaction === reaction)
  if (!player || reducedMotion.value) {
    return
  }
  const id = ++request
  for (const clip of players.value ?? []) {
    clip.pause()
  }
  try {
    player.currentTime = 0
    await player.play()
    if (id === request) {
      active.value = reaction
    }
  } catch {
    if (id === request) {
      active.value = undefined
      if (reaction !== "idle") {
        void play("idle")
      }
    }
  }
}

const finish = (reaction: Reaction) => {
  if (active.value !== reaction) {
    return
  }
  if (reaction === "idle") {
    active.value = undefined
  } else {
    void play("idle")
  }
}

watch(reducedMotion, (reduced) => {
  request++
  active.value = reduced ? undefined : "idle"
})
watch(() => props.waving, (waving) => {
  if (waving) {
    void play("wave")
  }
})
watch(() => props.errorCount, () => {
  void play("error")
})
</script>

<style scoped>
.droid {
  position: relative;
  isolation: isolate;
  width: min(100%, 550px);
  aspect-ratio: 5 / 4;
}

.droid > * {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  opacity: 0;
}

.droid > .visible {
  opacity: 1;
}

/* Blend an interrupted breath into the neutral opening pose without dimming the ink. */
@media (prefers-reduced-motion: no-preference) {
  .droid > * {
    mix-blend-mode: plus-lighter;
    transition: opacity 120ms linear;
  }
}
</style>
