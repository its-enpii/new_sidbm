<script setup>
import { ref } from 'vue';

defineProps({
    padded: { type: Boolean, default: true },
    density: {
        type: String,
        default: 'standard',
        validator: (value) => ['standard', 'dense'].includes(value),
    },
    bordered: { type: Boolean, default: false },
});

const root = ref(null);
defineExpose({ root });
</script>

<template>
    <section ref="root" class="min-w-0 card-shadow rounded-xl bg-surface-container-lowest" :class="[padded && (density === 'dense' ? 'p-4 sm:p-5' : 'p-6'), bordered && 'border border-outline-variant']">
        <header v-if="$slots.header" class="mb-6 flex min-w-0 items-center justify-between gap-4">
            <slot name="header" />
        </header>
        <slot />
    </section>
</template>
