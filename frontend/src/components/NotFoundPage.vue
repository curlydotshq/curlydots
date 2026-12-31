<template>
  <AppLayout v-if="authStore.isAuthenticated">
    <NotFoundState kind="page" authenticated :path="route.fullPath" />
  </AppLayout>
  <AuthLayout v-else>
    <NotFoundState kind="page" :authenticated="false" :path="route.fullPath" />
  </AuthLayout>
</template>

<script setup lang="ts">
import { useRoute } from "vue-router"

import AppLayout from "../layouts/AppLayout.vue"
import AuthLayout from "../layouts/AuthLayout.vue"
import useAuthStore from "../modules/auth/stores/auth"
import NotFoundState from "./NotFoundState.vue"

const route = useRoute()
const authStore = useAuthStore()
</script>
