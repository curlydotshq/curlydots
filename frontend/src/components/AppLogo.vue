<template>
  <div class="app-logo">
    <div class="logo-icon">
      <picture>
        <img width="32" height="32" src="/curlydots-logo-inverse.svg" alt="CurlyDots logo" />
      </picture>
    </div>
    <span class="logo-text">CurlyDots</span>
  </div>
</template>

<style scoped>
.app-logo {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  padding: 0.5rem;
}

.logo-icon {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 2rem;
  height: 2rem;
  color: var(--p-primary-contrast-color);
  border-radius: var(--p-content-border-radius);
}

.logo-icon svg {
  width: 1.25rem;
  height: 1.25rem;
}

.logo-text {
  font-size: 0.9375rem;
  font-weight: 600;
  color: var(--p-text-color);
}
</style>
