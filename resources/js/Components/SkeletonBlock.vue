<script setup>
defineProps({
  loading: { type: Boolean, default: true },
  variant: { type: String, default: 'card' },
  rows: { type: Number, default: 3 },
});
</script>

<template>
  <div v-if="loading" aria-busy="true">
    <div v-if="variant === 'kpi'" class="grid grid-cols-2 md:grid-cols-4 gap-4">
      <div v-for="n in 4" :key="n" class="skeleton h-24 w-full rounded-box"></div>
    </div>

    <div v-else-if="variant === 'table'" class="flex flex-col gap-2">
      <div v-for="n in rows" :key="n" class="skeleton h-11 w-full rounded-box"></div>
    </div>

    <div v-else class="card bg-base-200 p-4 gap-3">
      <div class="flex items-center gap-3">
        <div class="skeleton h-10 w-10 shrink-0 rounded-full"></div>
        <div class="flex flex-col gap-2 flex-1">
          <div class="skeleton h-4 w-1/3"></div>
          <div class="skeleton h-3 w-1/2"></div>
        </div>
      </div>
      <div class="skeleton h-28 w-full"></div>
    </div>
  </div>
  <slot v-else />
</template>
