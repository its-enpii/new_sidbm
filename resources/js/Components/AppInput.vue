<script setup>
defineOptions({ inheritAttrs: false });

import { useId } from 'vue';
import AppIcon from './AppIcon.vue';
import AppTooltip from './AppTooltip.vue';

const model = defineModel({ type: [String, Number], default: '' });
const props = defineProps({
    id: { type: String, default: null },
    label: { type: String, default: '' },
    type: { type: String, default: 'text' },
    icon: { type: String, default: null },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    placeholder: { type: String, default: null },
    readonly: { type: Boolean, default: false },
    hideLabel: { type: Boolean, default: false },
    tooltip: { type: String, default: null },
});

const generatedId = useId();
const inputId = props.id || generatedId;
</script>

<template>
    <div class="min-w-0 space-y-2">
        <div v-if="label && !hideLabel" class="flex items-center gap-1.5 ml-1">
            <label :for="inputId" class="block text-sm font-medium text-primary">{{ label }}</label>
            <AppTooltip v-if="tooltip" :id="`${inputId}-tooltip`" :text="tooltip" />
        </div>
        <label v-else-if="label" :for="inputId" class="sr-only">{{ label }}</label>
        <div class="relative">
            <AppIcon v-if="icon" :name="icon" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-lg text-outline" />
            <input
                :id="inputId"
                v-model="model"
                :type="type"
                :aria-label="label || placeholder || undefined"
                :aria-invalid="Boolean(error)"
                :aria-describedby="[
                    error && `${inputId}-error`,
                    tooltip && `${inputId}-tooltip`
                ].filter(Boolean).join(' ') || undefined"
                :readonly="readonly"
                :placeholder="readonly ? undefined : placeholder"
                class="h-10 w-full truncate rounded-lg border bg-surface-container-lowest px-3 text-[13px] text-primary transition placeholder:text-outline focus:border-primary-container focus:ring-2 focus:ring-primary-container/10 focus:outline-none read-only:cursor-default read-only:bg-surface-container-low read-only:text-on-surface-variant"
                :class="[icon && 'pl-10', $slots.trailing && 'pr-12', error ? 'border-error' : 'border-outline-variant']"
                v-bind="$attrs"
            >
            <div v-if="$slots.trailing" class="absolute right-2 top-1/2 flex h-10 -translate-y-1/2 items-center justify-center">
                <slot name="trailing" />
            </div>
        </div>
        <p v-if="error" :id="`${inputId}-error`" class="ml-1 text-sm text-error">{{ error }}</p>
    </div>
</template>
