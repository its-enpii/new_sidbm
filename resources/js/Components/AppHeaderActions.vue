<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import AppButton from './AppButton.vue';
import AppIcon from './AppIcon.vue';
import AppIconButton from './AppIconButton.vue';

const props = defineProps({
    items: { type: Array, required: true },
    maxVisible: { type: Number, default: 2 },
});

const root = ref(null);
const menu = ref(null);
const menuOpen = ref(false);

const visibleItems = computed(() => props.items.filter((item) => item.visible !== false));
const primaryItems = computed(() => visibleItems.value.slice(0, props.maxVisible));
const overflowItems = computed(() => visibleItems.value.slice(props.maxVisible));

const menuitemClass = 'flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm font-medium text-primary transition-colors hover:bg-surface-container-low focus:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:cursor-not-allowed disabled:opacity-60 disabled:hover:bg-transparent';

function closeMenu() {
    menuOpen.value = false;
}

function toggleMenu() {
    menuOpen.value = !menuOpen.value;
    if (!menuOpen.value) return;

    nextTick(() => {
        menu.value?.querySelector('[role="menuitem"]:not([disabled])')?.focus();
    });
}

function choose(item) {
    closeMenu();
    item.onSelect?.(item);
}

function onDocumentClick(event) {
    if (menuOpen.value && !root.value?.contains(event.target)) closeMenu();
}

function onKeydown(event) {
    if (!menuOpen.value) return;
    if (event.key === 'Escape') {
        event.preventDefault();
        closeMenu();
    }
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;

    event.preventDefault();
    const menuitems = [...(menu.value?.querySelectorAll('[role="menuitem"]:not([disabled])') || [])];
    const index = menuitems.indexOf(document.activeElement);
    const nextIndex = event.key === 'ArrowDown' ? index + 1 : index - 1;
    (menuitems[(nextIndex + menuitems.length) % menuitems.length] ?? menuitems[0])?.focus();
}

onMounted(() => {
    document.addEventListener('mousedown', onDocumentClick);
    document.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    document.removeEventListener('mousedown', onDocumentClick);
    document.removeEventListener('keydown', onKeydown);
});
</script>

<template>
    <div v-if="primaryItems.length || overflowItems.length" class="inline-flex flex-wrap items-center gap-2">
        <slot name="primary" :items="visibleItems">
            <template v-for="item in primaryItems" :key="item.key">
                <a
                    v-if="item.href && !item.disabled"
                    :href="item.href"
                    :target="item.target"
                    :rel="item.target === '_blank' ? 'noopener' : undefined"
                    :class="item.class"
                >
                    <AppIconButton
                        v-if="item.iconOnly"
                        :name="item.icon"
                        :tone="item.tone || 'neutral'"
                        :rounded="item.rounded || 'lg'"
                        :filled="item.filled || false"
                        :aria-label="item.label"
                    />
                    <AppButton
                        v-else
                        :type="item.type || 'button'"
                        :variant="item.variant || 'secondary'"
                        :size="item.size || 'compact'"
                        :icon="item.icon"
                    >
                        {{ item.label }}
                    </AppButton>
                </a>
                <AppIconButton
                    v-else-if="item.iconOnly"
                    :name="item.icon"
                    :tone="item.tone || 'neutral'"
                    :rounded="item.rounded || 'lg'"
                    :filled="item.filled || false"
                    :aria-label="item.label"
                    :class="item.class"
                    @click="choose(item)"
                />
                <AppButton
                    v-else
                    :type="item.type || 'button'"
                    :variant="item.variant || 'secondary'"
                    :size="item.size || 'compact'"
                    :icon="item.icon"
                    :disabled="item.disabled"
                    :class="item.class"
                    @click="choose(item)"
                >
                    {{ item.label }}
                </AppButton>
            </template>
        </slot>

        <div v-if="overflowItems.length" ref="root" class="relative">
            <AppIconButton
                name="more_horiz"
                aria-label="Aksi lain"
                :aria-expanded="menuOpen"
                :aria-haspopup="true"
                @click="toggleMenu"
            />
            <Transition
                enter-active-class="transition duration-150 ease-out"
                enter-from-class="transform scale-95 opacity-0 -translate-y-1"
                enter-to-class="transform scale-100 opacity-100 translate-y-0"
                leave-active-class="transition duration-100 ease-in"
                leave-from-class="transform scale-100 opacity-100 translate-y-0"
                leave-to-class="transform scale-95 opacity-0 -translate-y-1"
            >
                <div
                    v-if="menuOpen"
                    ref="menu"
                    role="menu"
                    aria-label="Aksi lain"
                    class="absolute right-0 top-12 z-50 w-64 max-w-[calc(100vw-2rem)] rounded-xl border border-outline-variant bg-surface-container-lowest p-2 shadow-2xl"
                >
                    <button
                        v-for="item in overflowItems.filter((overflowItem) => !overflowItem.href || overflowItem.disabled)"
                        :key="item.key"
                        :type="item.type || 'button'"
                        role="menuitem"
                        :disabled="item.disabled"
                        :class="menuitemClass"
                        @click="choose(item)"
                    >
                        <AppIcon v-if="item.icon" :name="item.icon" class="shrink-0 text-lg text-on-surface-variant" />
                        <span class="min-w-0 flex-1 truncate">{{ item.label }}</span>
                    </button>
                    <a
                        v-for="item in overflowItems.filter((overflowItem) => overflowItem.href && !overflowItem.disabled)"
                        :key="item.key"
                        role="menuitem"
                        :href="item.href"
                        :target="item.target"
                        :rel="item.target === '_blank' ? 'noopener' : undefined"
                        :class="menuitemClass"
                        @click="closeMenu"
                    >
                        <AppIcon v-if="item.icon" :name="item.icon" class="shrink-0 text-lg text-on-surface-variant" />
                        <span class="min-w-0 flex-1 truncate">{{ item.label }}</span>
                    </a>
                </div>
            </Transition>
        </div>
    </div>
</template>
