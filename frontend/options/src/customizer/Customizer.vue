<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Message } from '@arco-design/web-vue';
import { createApi } from '../lib/api';
import BlockEditor from './components/BlockEditor.vue';
import CustomizerNav from './components/CustomizerNav.vue';
import CustomizerTopBar from './components/CustomizerTopBar.vue';
import PreviewStage from './components/PreviewStage.vue';
import SettingsPanel from './components/SettingsPanel.vue';
import { useBlockDrag } from './composables/useBlockDrag';
import type { PreviewBlockRect } from './composables/usePreviewBridge';
import { useSettingsSchema } from './composables/useSettingsSchema';
import {
    mappedBlockFields,
    normalizeBlockEntries,
    normalizeBlockTargets,
    reorderBlockEntries,
    setBlockData,
    setBlockVariant,
} from './lib/blocks';
import type { BlockFieldMap } from './lib/blocks';
import type { CustomizerPayload, PreviewDevice } from './types';

const payload: CustomizerPayload = (
    window as unknown as { ttdfCustomizerInfo?: CustomizerPayload }
).ttdfCustomizerInfo ?? {};
const request = createApi(String(payload.apiUrl || ''), String(payload.nonce || ''));

const schema = useSettingsSchema(request);
const {
    tabs,
    values,
    activeTab,
    activeSection,
    loading,
    error,
    dirty,
    components,
    templateSlots,
    categories,
    currentTab,
    currentSection,
    allFields,
    fieldGroups,
    htmlBlocks,
    load,
    selectTab,
    selectSection,
    updateValue,
    markSaved,
} = schema;

const saving = ref(false);
const previewOpen = ref(true);
const compactQuery = window.matchMedia('(max-width: 900px)');
const isCompact = ref(compactQuery.matches);
const drawerOpen = ref(false);
const drawerTab = ref<'nav' | 'settings'>('nav');
const previewKey = ref(0);
const device = ref<PreviewDevice>('desktop');
const previewStage = ref<{ getFrame: () => HTMLIFrameElement | null } | null>(null);
const editing = ref<{ index: number; name: string; rect: PreviewBlockRect } | null>(null);
const activeBlockField = ref('');

const previewWidth = computed(() => (
    device.value === 'mobile' ? '390px' : device.value === 'tablet' ? '834px' : '100%'
));
const dragField = computed(() => drag.field.value);
const blockFields = computed<BlockFieldMap>(() => normalizeBlockTargets(payload.blockFields));
const blockTargets = computed(() => mappedBlockFields(allFields.value, blockFields.value));
// Resolve every preview target against the admin origin. A `siteUrl` on a
// different host/port would make the iframe cross-origin, `contentDocument`
// null, and the bridge could not inject the drag/edit toolbar at all.
const resolvePreview = (raw: string): string => {
    try {
        const url = new URL(raw, window.location.href);

        return (url.pathname || '/') + url.search;
    } catch {
        return '/';
    }
};
// Each block field can target a different page type and column. The customizer
// previews the field the user just clicked, so several `Blocks` fields can
// share one settings section without fighting over the preview.
// Global zones such as the sidebar are declared as `kind: 'any'`: they render
// on every page type, so the preview keeps whatever page the user was on.
const previewKind = ref('home');
const previewUrl = computed(() => {
    const previews = payload.previewUrls ?? {};
    const field = dragField.value?.name ?? activeBlockField.value;
    const declared = blockFields.value[field]?.kind ?? 'home';
    const kind = declared === 'any' ? previewKind.value : declared;
    const raw = String(previews[kind] || previews.home || payload.siteUrl || '/');

    return resolvePreview(raw);
});
const editingBlocks = computed(() => {
    const name = dragField.value?.name;

    return name ? normalizeBlockEntries(values[name]) : [];
});
const editingEntry = computed(() => (
    editing.value ? editingBlocks.value[editing.value.index] ?? null : null
));
const editingMeta = computed(() => (
    editing.value ? drag.catalog.value[editing.value.name] ?? null : null
));
const editingAnchor = computed(() => {
    const rect = editing.value?.rect;
    const frame = previewStage.value?.getFrame();
    if (!rect || !frame) {
        return { left: 12, top: 12 };
    }

    const width = frame.clientWidth || 0;
    const height = frame.clientHeight || 0;
    const panel = 320;
    const minHeight = 300;

    return {
        left: Math.min(Math.max(12, rect.left), Math.max(12, width - panel - 12)),
        top: Math.min(Math.max(12, rect.top), Math.max(12, height - minHeight - 12)),
    };
});
const editingMaxHeight = computed(() => {
    const frame = previewStage.value?.getFrame();
    const height = frame?.clientHeight ?? 560;

    return Math.max(220, Math.min(560, height - editingAnchor.value.top - 12));
});
let repositionAttempts = 0;
let repositionTimer: number | null = null;

const drag = useBlockDrag({
    getFields: () => allFields.value,
    getBlockFields: () => blockFields.value,
    getActiveFieldName: () => activeBlockField.value,
    getFrame: () => previewStage.value?.getFrame() ?? null,
    previewOpen: () => previewOpen.value,
    reloadPreview: () => {
        previewKey.value += 1;
    },
    reorder: async (name, from, to) => {
        closeEditor(false);
        updateValue(name, reorderBlockEntries(values[name], from, to));
        await save(true);
    },
    edit: (index, name, rect) => {
        repositionAttempts = 0;
        if (repositionTimer !== null) {
            window.clearTimeout(repositionTimer);
            repositionTimer = null;
        }
        editing.value = { index, name, rect };
        drag.markEditing(index);
        bindPreviewViewport();
    },
    dismissEditor: () => {
        if (editing.value) {
            closeEditor();
        }
    },
    onFieldRequest: (name) => focusBlockField(name),
});
const dragStatus = drag.status;
const dragHint = drag.hint;
const activeTargetName = computed(() => {
    const current = activeBlockField.value || drag.field.value?.name || '';
    if (blockTargets.value.some((target) => target.name === current)) {
        return current;
    }

    return blockTargets.value[0]?.name ?? '';
});
// Global zones (`kind: any`) keep previewing the last concrete page type.
watch(activeTargetName, (name) => {
    const kind = blockFields.value[name]?.kind ?? '';
    if (kind !== '' && kind !== 'any') {
        previewKind.value = kind;
    }
}, { immediate: true });
const slotLabel = (slot: string): string => {
    if (slot === 'left') {
        return '左侧栏';
    }
    if (slot === 'right') {
        return '右侧栏';
    }
    if (slot === 'sidebar') {
        return '侧栏';
    }

    return '主区域';
};

const openMenu = () => {
    drawerTab.value = 'nav';
    drawerOpen.value = true;
};
const focusBlockField = (name: string) => {
    if (blockFields.value[name] === undefined) {
        return;
    }
    // Reveal the owning section even when the field is already active.
    revealBlockField(name);
    if (name === activeBlockField.value) {
        return;
    }
    closeEditor(false);
    activeBlockField.value = name;
};
const selectDrawerTab = (id: string) => {
    selectTab(id);
    drawerOpen.value = false;
};
const syncCompact = (event: MediaQueryListEvent) => {
    isCompact.value = event.matches;
    if (event.matches) {
        previewOpen.value = true;
    } else {
        drawerOpen.value = false;
    }
};

let editTimer: number | null = null;
const queueEditSave = () => {
    if (editTimer !== null) {
        window.clearTimeout(editTimer);
    }
    editTimer = window.setTimeout(() => {
        editTimer = null;
        void save(true, true);
    }, 700);
};

const closeEditor = (flush = true) => {
    repositionAttempts = 0;
    if (repositionTimer !== null) {
        window.clearTimeout(repositionTimer);
        repositionTimer = null;
    }
    if (editTimer !== null) {
        window.clearTimeout(editTimer);
        editTimer = null;
        if (flush) {
            void save(true, true);
        }
    }
    editing.value = null;
    drag.markEditing(null);
};

/**
 * Jump the settings panel to the section that owns a Blocks field, so editing a
 * widget in the preview also reveals its controls (WordPress behaviour).
 */
const revealBlockField = (name: string) => {
    for (const tab of tabs.value) {
        for (const section of tab.sections) {
            const owns = (section.fields ?? []).some((field) => field.name === name);
            if (!owns) {
                continue;
            }
            if (activeTab.value !== tab.id) {
                selectTab(tab.id);
            }
            if (activeSection.value !== section.id) {
                selectSection(section.id);
            }

            return;
        }
    }
};

const selectBlockTarget = (value: unknown) => {
    const name = String(value || '');
    if (
        name === ''
        || name === activeTargetName.value
        || !blockTargets.value.some((target) => target.name === name)
    ) {
        return;
    }

    closeEditor(false);
    activeBlockField.value = name;
    revealBlockField(name);
};

const repositionEditor = () => {
    const current = editing.value;
    if (!current) {
        return;
    }

    const rect = drag.blockRect(current.index);
    if (!rect || (rect.width <= 0 && rect.height <= 0)) {
        // A preview refresh briefly replaces the block nodes. Keep the editor
        // open and retry before treating the block as removed.
        if (repositionAttempts < 24) {
            repositionAttempts += 1;
            if (repositionTimer !== null) {
                window.clearTimeout(repositionTimer);
            }
            repositionTimer = window.setTimeout(() => {
                repositionTimer = null;
                repositionEditor();
            }, 80);

            return;
        }
        closeEditor(false);

        return;
    }
    repositionAttempts = 0;
    if (
        rect.left === current.rect.left
        && rect.top === current.rect.top
        && rect.width === current.rect.width
        && rect.height === current.rect.height
    ) {
        return;
    }

    editing.value = { ...current, rect };
};

let boundWindow: Window | null = null;
const onPreviewViewportChange = () => repositionEditor();
const bindPreviewViewport = () => {
    const win = previewStage.value?.getFrame()?.contentWindow ?? null;
    if (boundWindow === win) {
        return;
    }
    if (boundWindow) {
        boundWindow.removeEventListener('scroll', onPreviewViewportChange);
        boundWindow.removeEventListener('resize', onPreviewViewportChange);
    }
    boundWindow = win;
    if (win) {
        win.addEventListener('scroll', onPreviewViewportChange, { passive: true });
        win.addEventListener('resize', onPreviewViewportChange);
    }
};

const onPreviewLoad = () => {
    drag.onFrameLoad();
    bindPreviewViewport();
    window.setTimeout(repositionEditor, 0);
};

const updateEditingData = (name: string, value: unknown) => {
    const field = dragField.value?.name;
    const current = editing.value;
    if (!field || !current) {
        return;
    }

    values[field] = setBlockData(values[field], current.index, name, value);
    dirty.value = true;
    queueEditSave();
};

const updateEditingVariant = (variant: string) => {
    const field = dragField.value?.name;
    const current = editing.value;
    if (!field || !current) {
        return;
    }

    values[field] = setBlockVariant(values[field], current.index, variant);
    dirty.value = true;
    queueEditSave();
};

let saveChain: Promise<boolean> = Promise.resolve(true);
const save = (reloadPreview = true, silent = false): Promise<boolean> => {
    const task = async () => {
        saving.value = true;
        try {
            await request('/options', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ...values }),
            });
            markSaved();
            dragHint.value = '已保存';
            if (reloadPreview) {
                await drag.requestRefresh();
                drag.markEditing(editing.value?.index ?? null);
                repositionEditor();
            }
            if (!silent) {
                Message.success('设置已保存');
            }
            return true;
        } catch (reason) {
            if (!silent) {
                Message.error(reason instanceof Error ? reason.message : '保存失败');
            }
            return false;
        } finally {
            saving.value = false;
        }
    };
    saveChain = saveChain.then(task, task);

    return saveChain;
};

const refreshPreview = async () => {
    if (dirty.value) {
        await save(true);

        return;
    }
    await drag.requestRefresh();
};

watch(previewOpen, (open) => {
    if (!open) {
        closeEditor();
        drag.cleanup();
    }
});

watch(currentSection, (section) => {
    const candidate = section?.fields.find((field) => {
        const name = String(field.name || '');

        return field.type === 'Blocks' && blockFields.value[name] !== undefined;
    });
    const name = String(candidate?.name || '');
    if (name === '' || name === activeTargetName.value) {
        return;
    }

    closeEditor(false);
    activeBlockField.value = name;
});

const onKeydown = (event: KeyboardEvent) => {
    if (event.key === 'Escape' && editing.value) {
        closeEditor();
    }
};

const beforeUnload = (event: BeforeUnloadEvent) => {
    if (dirty.value) {
        event.preventDefault();
        event.returnValue = '';
    }
};

onMounted(() => {
    void load();
    compactQuery.addEventListener('change', syncCompact);
    window.addEventListener('beforeunload', beforeUnload);
    window.addEventListener('keydown', onKeydown);
    window.addEventListener('resize', onPreviewViewportChange);
});

onBeforeUnmount(() => {
    compactQuery.removeEventListener('change', syncCompact);
    window.removeEventListener('beforeunload', beforeUnload);
    window.removeEventListener('keydown', onKeydown);
    window.removeEventListener('resize', onPreviewViewportChange);
    if (boundWindow) {
        boundWindow.removeEventListener('scroll', onPreviewViewportChange);
        boundWindow.removeEventListener('resize', onPreviewViewportChange);
        boundWindow = null;
    }
    if (editTimer !== null) {
        window.clearTimeout(editTimer);
    }
    if (repositionTimer !== null) {
        window.clearTimeout(repositionTimer);
        repositionTimer = null;
    }
});
</script>

<template>
    <div class="customizer">
        <CustomizerTopBar
            :payload="payload"
            :device="device"
            :preview-open="previewOpen"
            :menu-open="drawerOpen"
            :saving="saving"
            @update:device="device = $event"
            @toggle-preview="previewOpen = !previewOpen"
            @open-menu="openMenu"
            @refresh="refreshPreview"
            @save="save(true)"
        />

        <div class="cz-body">
            <CustomizerNav
                v-if="!isCompact"
                :tabs="tabs"
                :active-tab="activeTab"
                :loading="loading"
                @select="selectTab"
            />

            <PreviewStage
                v-if="previewOpen"
                ref="previewStage"
                :key="previewKey"
                :url="previewUrl"
                :width="previewWidth"
                :toolbar="blockTargets.length > 0 || dragStatus !== ''"
                @load="onPreviewLoad"
            >
                <template #toolbar>
                    <div class="cz-edit-target">
                        <span class="cz-edit-target-label">编辑目标</span>
                        <a-select
                            v-if="blockTargets.length > 0"
                            :model-value="activeTargetName"
                            size="small"
                            class="cz-edit-target-select"
                            aria-label="选择预览编辑目标"
                            @change="selectBlockTarget"
                        >
                            <a-option
                                v-for="target in blockTargets"
                                :key="target.name"
                                :value="target.name"
                            >
                                {{ target.label }} · {{ slotLabel(target.slot) }}
                            </a-option>
                        </a-select>
                    </div>
                    <span class="cz-drag-status">{{ dragStatus }}</span>
                </template>
                <template #overlay>
                    <BlockEditor
                        v-if="editing && editingEntry && editingMeta"
                        :label="editingMeta.label"
                        :block-name="editingMeta.name"
                        :left="editingAnchor.left"
                        :top="editingAnchor.top"
                        :max-height="editingMaxHeight"
                        :variants="editingMeta.variants"
                        :variant="editingEntry.variant ?? ''"
                        :fields="editingMeta.fields"
                        :data="editingEntry.data ?? {}"
                        :components="components"
                        :slots="templateSlots"
                        :categories="categories"
                        :api-url="payload.apiUrl"
                        :nonce="payload.nonce"
                        @close="closeEditor"
                        @update-variant="updateEditingVariant"
                        @update-data="updateEditingData"
                    />
                </template>
            </PreviewStage>

            <SettingsPanel
                v-if="!isCompact"
                :loading="loading"
                :error="error"
                :sections="currentTab?.sections ?? []"
                :active-section="activeSection"
                :current-section="currentSection"
                :html-blocks="htmlBlocks"
                :field-groups="fieldGroups"
                :values="values"
                :components="components"
                :slots="templateSlots"
                :categories="categories"
                :api-url="payload.apiUrl"
                :nonce="payload.nonce"
                @select-section="selectSection"
                @update-value="updateValue"
                @focus-field="focusBlockField"
            />
        </div>

        <a-drawer
            v-if="isCompact"
            v-model:visible="drawerOpen"
            placement="right"
            width="min(92vw, 420px)"
            :footer="false"
            :body-style="{ padding: '0' }"
            unmount-on-close
        >
            <template #title>
                <div class="cz-drawer-head">
                    <span class="cz-drawer-title">菜单</span>
                    <div class="cz-drawer-tabs" role="tablist" aria-label="定制器菜单">
                        <button
                            type="button"
                            role="tab"
                            class="cz-drawer-tab"
                            :class="{ 'is-active': drawerTab === 'nav' }"
                            :aria-selected="drawerTab === 'nav'"
                            @click="drawerTab = 'nav'"
                        >页面</button>
                        <button
                            type="button"
                            role="tab"
                            class="cz-drawer-tab"
                            :class="{ 'is-active': drawerTab === 'settings' }"
                            :aria-selected="drawerTab === 'settings'"
                            @click="drawerTab = 'settings'"
                        >设置</button>
                    </div>
                </div>
            </template>

            <div class="cz-drawer-body">
                <CustomizerNav
                    v-if="drawerTab === 'nav'"
                    :tabs="tabs"
                    :active-tab="activeTab"
                    :loading="loading"
                    embedded
                    @select="selectDrawerTab"
                />
                <SettingsPanel
                    v-else
                    :loading="loading"
                    :error="error"
                    :sections="currentTab?.sections ?? []"
                    :active-section="activeSection"
                    :current-section="currentSection"
                    :html-blocks="htmlBlocks"
                    :field-groups="fieldGroups"
                    :values="values"
                    :components="components"
                    :slots="templateSlots"
                    :categories="categories"
                    :api-url="payload.apiUrl"
                    :nonce="payload.nonce"
                    embedded
                    @select-section="selectSection"
                    @update-value="updateValue"
                    @focus-field="focusBlockField"
                />
            </div>
        </a-drawer>
    </div>
</template>

<style scoped>
.customizer {
    --cz-bg: #f3f4f6;
    --cz-surface: #fff;
    --cz-ink: #18181b;
    --cz-muted: #71717a;
    --cz-line: #e4e4e7;
    display: flex;
    flex-direction: column;
    height: 100vh;
    height: 100dvh;
    overflow: hidden;
    background: var(--cz-bg);
    color: var(--cz-ink);
    font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif;
}
.cz-body {
    display: grid;
    flex: 1;
    grid-template-columns: 190px minmax(0, 1fr) 380px;
    min-height: 0;
}
.cz-drag-status {
    overflow: hidden;
    min-width: 0;
    color: var(--cz-muted);
    text-overflow: ellipsis;
    white-space: nowrap;
}
.cz-edit-target {
    display: flex;
    min-width: 0;
    align-items: center;
    gap: 8px;
}
.cz-edit-target-label {
    flex: none;
    color: var(--cz-muted);
    font-size: 11px;
    letter-spacing: 0.04em;
}
.cz-edit-target-select {
    width: 210px;
}
@media (max-width: 900px) {
    .cz-edit-target {
        flex: 1 1 100%;
    }
    .cz-edit-target-select {
        width: min(100%, 240px);
    }
}
.cz-drawer-head {
    --cz-ink: #18181b;
    --cz-muted: #71717a;
    --cz-line: #e4e4e7;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    min-width: 0;
}
.cz-drawer-title {
    font-size: 13px;
    font-weight: 600;
}
.cz-drawer-tabs {
    display: inline-flex;
    flex: none;
    gap: 2px;
    padding: 2px;
    border: 1px solid var(--cz-line);
    border-radius: 999px;
}
.cz-drawer-tab {
    padding: 3px 11px;
    border: 0;
    border-radius: 999px;
    background: transparent;
    color: var(--cz-muted);
    font-size: 12px;
    cursor: pointer;
}
.cz-drawer-tab.is-active {
    background: var(--cz-ink);
    color: #fff;
}
.cz-drawer-body {
    --cz-ink: #18181b;
    --cz-muted: #71717a;
    --cz-line: #e4e4e7;
    --cz-surface: #fff;
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
}
.cz-drawer-body > * {
    flex: 1 1 auto;
    min-height: 0;
}
@media (max-width: 1320px) {
    .cz-body {
        grid-template-columns: 176px minmax(0, 1fr) 350px;
    }
}
@media (max-width: 1180px) {
    .cz-body {
        grid-template-columns: 160px minmax(0, 1fr) 320px;
    }
}
@media (max-width: 900px) {
    .cz-body {
        display: flex;
        flex-direction: column;
        overflow: hidden;
    }
}
</style>
