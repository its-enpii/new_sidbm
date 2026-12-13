<script setup>
defineOptions({ inheritAttrs: false });

import { useId } from 'vue';
import AppIcon from './AppIcon.vue';

const model = defineModel({ type: String, default: '' });
const props = defineProps({
    id: { type: String, default: null },
    label: { type: String, default: '' },
    icon: { type: String, default: null },
    hideLabel: { type: Boolean, default: false },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    placeholder: { type: String, default: null },
    readonly: { type: Boolean, default: false },
});

const inputId = props.id || useId();
</script>

<template>
    <div class="space-y-2">
        <label v-if="label && !hideLabel" :for="inputId" class="ml-1 block text-sm font-medium text-primary">{{ label }}</label>
        <label v-else-if="label" :for="inputId" class="sr-only">{{ label }}</label>
        <div class="relative">
            <AppIcon v-if="icon" :name="icon" class="pointer-events-none absolute left-3 top-2.5 text-lg text-outline" />
            <textarea
                :id="inputId"
                v-model="model"
                :aria-label="label || placeholder || undefined"
                :aria-invalid="Boolean(error)"
                :aria-describedby="error ? `${inputId}-error` : undefined"
                :readonly="readonly"
                :placeholder="readonly ? undefined : placeholder"
                class="min-h-10 w-full resize-y rounded-lg border bg-surface-container-lowest px-3 py-2 text-[13px] text-primary transition placeholder:text-outline focus:border-primary-container focus:ring-2 focus:ring-primary-container/10 focus:outline-none read-only:cursor-default read-only:bg-surface-container-low read-only:text-on-surface-variant"
                :class="[icon && 'pl-10', error ? 'border-error' : 'border-outline-variant']"
                v-bind="$attrs"
            />
        </div>
        <p v-if="error" :id="`${inputId}-error`" class="ml-1 text-sm text-error">{{ error }}</p>
    </div>
</template>
