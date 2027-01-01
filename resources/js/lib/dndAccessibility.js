import { useMemo } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

function resolvePosition(item, getPosition) {
  const custom = getPosition?.(item);
  if (Number.isInteger(custom) && custom > 0) {
    return custom;
  }
  const index = item?.data?.current?.sortable?.index;
  return Number.isInteger(index) && index >= 0 ? index + 1 : null;
}

function cleanLabel(value) {
  if (typeof value !== "string" && typeof value !== "number") {
    return "";
  }
  return String(value).trim();
}

/**
 * Bangun objek `accessibility` terlokalisasi untuk `<DndContext>` dari `@dnd-kit/core`.
 *
 * Selalu menyebut nama item bila `getItemLabel` mengembalikannya; selain itu memakai posisi
 * 1-based (`sortable.index` atau `getPosition`) atau kata generik — tidak pernah mengeluarkan
 * id mentah/acak ke pembaca layar.
 * @param {(key: string, params?: Record<string, string | number>) => string} t
 * @param {object} [options]
 * @param {(item: {id: string | number, data?: object} | null | undefined) => string | number | null | undefined} [options.getItemLabel]
 * @param {(item: {id: string | number, data?: object} | null | undefined) => number | null | undefined} [options.getPosition]
 * @returns {{announcements: object, screenReaderInstructions: {draggable: string}}}
 */
export function buildDndAccessibility(t, { getItemLabel, getPosition } = {}) {
  const describeItem = (item) => {
    const label = cleanLabel(getItemLabel?.(item));
    if (label) {
      return label;
    }
    const position = resolvePosition(item, getPosition);
    if (position !== null) {
      return t("core.common.dnd.item_position", { position });
    }
    return t("core.common.dnd.item_generic");
  };

  const describeTarget = (active, over) => {
    // Daftar yang berurut ulang langsung saat digeser membuat target = item itu sendiri: sebut posisinya, bukan namanya.
    const label =
      active?.id === over?.id ? "" : cleanLabel(getItemLabel?.(over));
    if (label) {
      return label;
    }
    const position = resolvePosition(over, getPosition);
    if (position !== null) {
      return t("core.common.dnd.position", { position });
    }
    return null;
  };

  return {
    screenReaderInstructions: {
      draggable: t("core.common.dnd.instructions"),
    },
    announcements: {
      onDragStart({ active }) {
        return t("core.common.dnd.picked_up", { item: describeItem(active) });
      },
      onDragOver({ active, over }) {
        const item = describeItem(active);
        const target = over ? describeTarget(active, over) : null;
        if (target) {
          return t("core.common.dnd.moved_over", { item, target });
        }
        return t("core.common.dnd.moved_no_target", { item });
      },
      onDragEnd({ active, over }) {
        const item = describeItem(active);
        const target = over ? describeTarget(active, over) : null;
        if (target) {
          return t("core.common.dnd.dropped_over", { item, target });
        }
        return t("core.common.dnd.dropped_no_target", { item });
      },
      onDragCancel({ active }) {
        return t("core.common.dnd.cancelled", { item: describeItem(active) });
      },
    },
  };
}

/**
 * Hook bersama untuk prop `accessibility` pada `<DndContext>`.
 * @param {object} [options]
 * @param {(item: {id: string | number, data?: object} | null | undefined) => string | number | null | undefined} [options.getItemLabel]
 * @param {(item: {id: string | number, data?: object} | null | undefined) => number | null | undefined} [options.getPosition]
 * @returns {{announcements: object, screenReaderInstructions: {draggable: string}}}
 */
export function useDndAccessibility({ getItemLabel, getPosition } = {}) {
  const { t } = useLaravelReactI18n();

  return useMemo(
    () => buildDndAccessibility(t, { getItemLabel, getPosition }),
    [t, getItemLabel, getPosition],
  );
}
