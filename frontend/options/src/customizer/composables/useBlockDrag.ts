import { computed, nextTick, ref, watch } from 'vue';
import type { SettingsField } from '../../lib/fields';
import { usePreviewBridge } from './usePreviewBridge';
import type { PreviewBlockRect, PreviewTarget } from './usePreviewBridge';
import {
    DEFAULT_BLOCK_FIELDS,
    blockCatalog,
    blockLabelMap,
    dragEnabled,
    mappedBlockFields,
} from '../lib/blocks';
import type { BlockFieldMap } from '../lib/blocks';

interface BlockDragOptions {
    getFields: () => SettingsField[];
    getBlockFields?: () => BlockFieldMap;
    getFrame: () => HTMLIFrameElement | null;
    previewOpen: () => boolean;
    reloadPreview: () => void;
    reorder: (field: string, from: number, to: number) => Promise<void>;
    edit: (field: string, index: number, block: string, rect: PreviewBlockRect) => void;
    dismissEditor: () => void;
}

/**
 * Drag/edit bridge for every `Blocks` field the preview can show at once.
 *
 * There is no "active field" any more: the sidebar, the rails and the page
 * column are all editable in the same pass, and a drop is confined to the field
 * that owns the dragged block.
 */
export function useBlockDrag(options: BlockDragOptions) {
    const hint = ref('');
    const blockFields = computed<BlockFieldMap>(() => (
        options.getBlockFields?.() ?? DEFAULT_BLOCK_FIELDS
    ));
    const mappedFields = computed(() => mappedBlockFields(options.getFields(), blockFields.value));

    const targets = computed<PreviewTarget[]>(() => mappedFields.value.map((item) => ({
        name: item.name,
        kind: item.kind,
        slot: item.slot,
    })));

    const fieldFor = (name: string): SettingsField | null => (
        mappedFields.value.find((item) => item.name === name)?.field ?? null
    );
    const catalogFor = (field: string): ReturnType<typeof blockCatalog> => (
        blockCatalog(fieldFor(field))
    );
    const labelsFor = (field: string): Record<string, string> => blockLabelMap(fieldFor(field));
    const hasEditor = (field: string, block: string): boolean => {
        const meta = catalogFor(field)[block];

        return Boolean(meta && (meta.fields.length > 0 || Object.keys(meta.variants).length > 0));
    };

    const status = computed(() => {
        if (mappedFields.value.length === 0) {
            return '当前主题没有可编辑的区块字段';
        }

        return hint.value;
    });

    const bridge = usePreviewBridge({
        getFrame: options.getFrame,
        getTargets: () => targets.value,
        getLabels: labelsFor,
        hasEditor,
        onReorder: (field, from, to) => {
            if (!dragEnabled(fieldFor(field))) {
                hint.value = '当前区块已关闭拖拽排序';

                return;
            }

            hint.value = '顺序已更新，正在同步预览…';
            void options.reorder(field, from, to);
        },
        onEdit: options.edit,
        onDismiss: options.dismissEditor,
        onUnavailable: (message) => {
            hint.value = message;
        },
    });

    const requestRefresh = async () => {
        if (!options.previewOpen()) {
            return;
        }

        const refreshed = await bridge.requestRefresh();
        if (!refreshed) {
            options.reloadPreview();
        }
    };

    const onFrameLoad = () => {
        hint.value = '';
        window.setTimeout(() => bridge.install(), 0);
    };

    watch([targets, () => options.previewOpen()], () => {
        void nextTick(() => bridge.install());
    });

    return {
        hint,
        targets,
        catalogFor,
        labelsFor,
        status,
        requestRefresh,
        onFrameLoad,
        install: bridge.install,
        markEditing: bridge.markEditing,
        blockRect: bridge.blockRect,
        cleanup: bridge.cleanup,
    };
}