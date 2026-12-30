/**
 * Komponen VariableItem - Menampilkan item variabel yang dapat di-drag ke canvas editor.
 * Mendukung tooltip token Handlebar, format mata uang/angka,
 * layout grid dengan label dan nilai, serta kolom nested untuk relasi.
 * @module VariableItem
 * @param {object} props
 * @param {string} props.path - Path parent dalam notasi dot
 * @param {string} props.name - Nama variabel
 * @param {string} props.type - Tipe variabel (relation, relations, doc, docInfo, company, dll)
 * @param {string} [props.parentType] - Tipe parent variabel
 * @param {Array} [props.columns] - Kolom-kolom nested untuk relasi
 * @param {string} [props.related] - Model relasi untuk fetch kolom
 * @param {string} [props.typeRelation] - Tipe relasi (basic, morph)
 */
import React from "react";
import { Collapsible, CollapsibleContent } from "@/Components/ui/collapsible";
import {
  Tooltip,
  TooltipContent,
  TooltipProvider,
  TooltipTrigger,
} from "@/Components/ui/tooltip";
import { ChevronRight } from "lucide-react";
import { useEditor } from "@grapesjs/react";
import { cn } from "@/lib/utils";
import { useLaravelReactI18n } from "laravel-react-i18n";
import axios from "axios";
import {
  getFormattedHandlebarToken,
  isFormattableType,
  getHandlebarToken,
  getDisplayLabel,
} from "../utils/variableTokenUtils";
import {
  buildVariableToken,
  getSimplifiedTokenDisplay,
  buildVariableDragPayload,
  tryInsertInlineVariableToken,
  extractLabelKeyFromToken,
  buildLabelComponent,
  buildTokenComponent,
  buildSubGridComponent,
} from "../utils/variableInsertUtils";
import { Button } from "@/Components/ui/button";

// Re-export untuk backward compatibility - consumer eksternal yang mengimport dari VariableItem.jsx
export { buildVariableDragPayload } from "../utils/variableInsertUtils";

function VariableItem({ path = "", titleTransLookup = {}, ...variable }) {
  const editor = useEditor();
  const { t } = useLaravelReactI18n();
  const fullKey = path ? `${path}.${variable.name}` : variable.name;
  const hasInlineColumns =
    Array.isArray(variable.columns) && variable.columns.length > 0;
  const relationModel = variable.related ?? null;
  const canFetchColumns =
    variable.typeRelation == "basic" && Boolean(relationModel);
  const isRelation =
    (variable.type === "relation" ||
      variable.type === "relations" ||
      variable.type === "doc" ||
      variable.type === "docInfo" ||
      variable.type === "company") &&
    (hasInlineColumns || canFetchColumns);

  const [nestedColumns, setNestedColumns] = React.useState(
    hasInlineColumns ? variable.columns : [],
  );
  const [isLoadingColumns, setIsLoadingColumns] = React.useState(false);
  const [hasFetchedColumns, setHasFetchedColumns] =
    React.useState(hasInlineColumns);
  const [columnsError, setColumnsError] = React.useState(null);
  const [isOpen, setIsOpen] = React.useState(false);

  // Menghasilkan token Handlebar untuk ditampilkan di tooltip
  const handlebarToken = React.useMemo(() => {
    return getHandlebarToken({ ...variable, name: fullKey });
  }, [variable, fullKey]);

  // Mengambil label tampilan variabel menggunakan terjemahan atau title
  const displayLabel = React.useMemo(() => {
    return getDisplayLabel(variable, t);
  }, [variable, t]);

  // Mengambil kolom nested dari API saat relasi di-expand - dipicu oleh canFetchColumns, hasFetchedColumns, relationModel
  const fetchColumns = React.useCallback(async () => {
    if (!canFetchColumns || isLoadingColumns || hasFetchedColumns) {
      return;
    }

    setIsLoadingColumns(true);
    setColumnsError(null);

    try {
      const response = await axios.get(
        window.route("model.columns", { model: relationModel }),
      );

      setNestedColumns(response?.data?.columns ?? []);
      setHasFetchedColumns(true);
    } catch (error) {
      console.error(error);
      setColumnsError(t("core.printTemplate.editor.load_columns_error"));
    } finally {
      setIsLoadingColumns(false);
    }
  }, [canFetchColumns, hasFetchedColumns, isLoadingColumns, relationModel, t]);

  // Menangani perubahan state buka/tutup collapsible - memicu fetch kolom jika belum ada
  const handleOpenChange = React.useCallback(
    async (open) => {
      setIsOpen(open);

      if (!open) {
        return;
      }

      if (!hasInlineColumns) {
        await fetchColumns();
      }
    },
    [fetchColumns, hasInlineColumns],
  );

  const toggleOpenState = async (event) => {
    event?.preventDefault?.();
    event?.stopPropagation?.();
    await handleOpenChange(!isOpen);
  };

  /**
   * Menyisipkan variabel ke canvas editor.
   * Alur eksekusi:
   * 1. Coba sisipkan inline jika komponen teks sedang diedit
   * 2. Jika komponen grid/subgrid dipilih, buat baris subgrid baru
   * 3. Jika komponen teks biasa dipilih, tambahkan span token
   * 4. Fallback: tambahkan paragraf baru dengan token
   *
   * Efek samping: memodifikasi canvas editor dan memicu event update
   */
  const handleInsert = async () => {
    if (!editor) return;

    const selected = editor.getSelected();
    // Gunakan token terformat untuk tipe currency/number (Requirement 1.9)
    const token = getFormattedHandlebarToken(variable, fullKey);

    // Coba sisipkan inline terlebih dahulu
    if (tryInsertInlineVariableToken(editor, selected, token, fullKey)) {
      return;
    }

    const payload = buildVariableDragPayload({
      variable,
      nestedColumns,
      displayLabel,
      fullKey,
      titleTransLookup,
    });
    const varPath = payload.fullKey || payload.name;

    // Helper lokal untuk menentukan tipe komponen di canvas
    const getComponentType = (component) =>
      component?.getType?.() || component?.get?.("type") || "";
    const isGridComponent = (component) => {
      const type = getComponentType(component);
      return (
        type === "gjsGrid" ||
        type === "grid" ||
        component?.is?.("gjsGrid") ||
        component?.is?.("grid")
      );
    };
    const isSubGridComponent = (component) => {
      const type = getComponentType(component);
      return (
        type === "gjsSubGrid" ||
        type === "subGrid" ||
        component?.is?.("gjsSubGrid") ||
        component?.is?.("subGrid")
      );
    };
    const resolveParentGridComponent = (component) => {
      let current = component;
      while (current) {
        if (isGridComponent(current)) {
          return current;
        }
        current = current.parent?.() || null;
      }
      return null;
    };

    const tokenValue =
      payload.formattedToken ||
      buildVariableToken({
        variableType: payload.type,
        parentType: payload.parentType,
        variablePath: varPath,
        keyName: payload.name,
      });

    // Cari target parent untuk menentukan modes
    const targetForMode = (() => {
      if (!selected) return null;
      const type = getComponentType(selected);
      if (type === "gjsGrid" || type === "gjsSubGrid") return selected;
      let cur = selected;
      while (cur) {
        const t = getComponentType(cur);
        if (t === "gjsGrid" || t === "gjsSubGrid") return cur;
        cur = cur.parent?.();
      }
      return null;
    })();

    const allowedModes = (() => {
      if (!targetForMode) return ["label", "token", "both"];
      const type = getComponentType(targetForMode);
      if (type === "gjsSubGrid") return ["label", "token"];
      return ["label", "token", "both"];
    })();

    // Minta mode insert ke user secara asinkron
    let selectedMode = "both";
    if (window.__printTemplateDropModeRequest) {
      selectedMode = await window.__printTemplateDropModeRequest(
        payload,
        allowedModes,
      );
      if (!selectedMode) return;
    }

    const payloadWithToken = {
      ...payload,
      formattedToken: tokenValue,
      simplifiedToken: getSimplifiedTokenDisplay(tokenValue, varPath),
      labelKey: extractLabelKeyFromToken(tokenValue),
    };

    // Custom Mode: jika <td> atau <th> dalam Custom Mode table dipilih, sisipkan token span sebagai child
    const selectedTag = (
      selected?.get?.("tagName") ||
      selected?.getTagName?.() ||
      ""
    ).toLowerCase();
    const isTableCell = selectedTag === "td" || selectedTag === "th";

    if (selected && isTableCell) {
      let current = selected.parent?.();
      let isInCustomModeTable = false;
      while (current) {
        if (
          current.getType?.() === "gjsRelationsTable" &&
          current.get?.("customMode") === true
        ) {
          isInCustomModeTable = true;
          break;
        }
        current = current.parent?.();
      }

      if (isInCustomModeTable) {
        const isBodyCell = (() => {
          let current = selected.parent?.();
          while (current) {
            const tag = (current.get?.("tagName") || "").toLowerCase();
            if (tag === "tbody") return true;
            if (tag === "thead") return false;
            current = current.parent?.();
          }
          return false;
        })();
        const customModeToken = (() => {
          if (!isBodyCell) return tokenValue;
          const fieldName = varPath
            .replace(/^doc\./, "")
            .split(".")
            .pop();
          if (payloadWithToken.type === "relation") {
            return `{{relation this.${fieldName}}}`;
          }
          return `{{this.${fieldName}}}`;
        })();
        const customPayload = {
          ...payloadWithToken,
          formattedToken: customModeToken,
          simplifiedToken: getSimplifiedTokenDisplay(customModeToken, varPath),
        };

        if (selectedMode === "both") {
          // Both: bungkus gjsGrid + gjsSubGrid
          const subgrid = buildSubGridComponent(customPayload);
          const gridWrapper = selected.components().add({ type: "gjsGrid" });
          gridWrapper.components().add(subgrid);
          editor.select(gridWrapper);
        } else if (selectedMode === "token") {
          const inserted = selected.components().add({
            type: "text",
            tagName: "span",
            selectable: true,
            editable: false,
            draggable: false,
            attributes: {
              "data-token": customModeToken,
              title: customModeToken,
              contenteditable: "false",
            },
            content: customPayload.simplifiedToken,
          });
          editor.select(inserted);
        } else {
          const labelComp = buildLabelComponent(customPayload);
          const inserted = selected.components().add(labelComp);
          editor.select(inserted);
        }
        return;
      }
    }

    // Jika komponen teks biasa dipilih, tambahkan span token ke dalamnya
    if (selected && selected.is("text")) {
      if (selectedMode === "label") {
        selected.components().add({
          type: "text",
          tagName: "span",
          selectable: true,
          editable: false,
          draggable: false,
          attributes: {
            "data-label-key": payloadWithToken.labelKey,
            title: payloadWithToken.labelKey,
            contenteditable: "false",
          },
          content: payloadWithToken.displayLabel || payloadWithToken.name,
        });
      } else {
        selected.components().add({
          type: "text",
          tagName: "span",
          selectable: true,
          editable: false,
          draggable: false,
          attributes: {
            "data-token": tokenValue,
            title: tokenValue,
            contenteditable: "false",
          },
          content: payloadWithToken.simplifiedToken,
        });
      }
    } else if (
      selected &&
      (isSubGridComponent(selected) || isGridComponent(selected))
    ) {
      const gridTarget = isGridComponent(selected)
        ? selected
        : resolveParentGridComponent(selected.parent?.() || null);

      if (gridTarget) {
        if (selectedMode === "both") {
          const addedComponent = gridTarget
            .components()
            .add(buildSubGridComponent(payloadWithToken));
          if (Array.isArray(addedComponent)) {
            editor.select(addedComponent[0] || gridTarget);
          } else {
            editor.select(addedComponent || gridTarget);
          }
        } else if (selectedMode === "token") {
          const addedComponent = gridTarget
            .components()
            .add(buildTokenComponent(payloadWithToken));
          editor.select(addedComponent);
        } else {
          const addedComponent = gridTarget
            .components()
            .add(buildLabelComponent(payloadWithToken));
          editor.select(addedComponent);
        }
        return;
      }
    } else {
      // Fallback: tambahkan paragraf baru dengan span token / label
      if (selectedMode === "both") {
        const gridWrapper = editor.addComponents({ type: "gjsGrid" });
        const gridComponent = Array.isArray(gridWrapper)
          ? gridWrapper[0]
          : gridWrapper;
        gridComponent.components().add(buildSubGridComponent(payloadWithToken));
        editor.select(gridComponent);
      } else if (selectedMode === "token") {
        editor.addComponents(buildTokenComponent(payloadWithToken));
      } else {
        editor.addComponents(buildLabelComponent(payloadWithToken));
      }
    }
  };

  const canDrag = variable.type !== "data" && variable.type !== "preferences";
  const didDragRef = React.useRef(false);

  /**
   * Menangani event drag start - mengirim data variabel dan informasi format ke canvas.
   *
   * Efek samping: mengatur dataTransfer dengan payload JSON variabel
   * @param {DragEvent} e - Event drag yang membawa dataTransfer
   */
  const handleDragStart = (e) => {
    if (!canDrag) {
      return;
    }

    didDragRef.current = true;

    const payload = buildVariableDragPayload({
      variable,
      nestedColumns,
      displayLabel,
      fullKey,
      titleTransLookup,
    });
    const serializedPayload = JSON.stringify(payload);

    e.dataTransfer.effectAllowed = "copy";
    e.dataTransfer.dropEffect = "copy";
    e.dataTransfer.setData("variable/json", serializedPayload);
    // Fallback cross-frame: beberapa browser memerlukan MIME type generik
    e.dataTransfer.setData("text/plain", serializedPayload);
  };

  const handleDragEnd = () => {
    window.setTimeout(() => {
      didDragRef.current = false;
    }, 0);
  };

  const handleItemClick = () => {
    if (didDragRef.current) {
      return;
    }

    if (
      variable.type === "relations" ||
      variable.type === "doc" ||
      variable.type === "docInfo" ||
      variable.type === "company"
    ) {
      return;
    }

    handleInsert();
  };

  // Item non-relasi dengan tooltip menampilkan token Handlebar
  if (!isRelation || variable.typeRelation == "morph") {
    if (variable.type == "relations") return null;
    return (
      <TooltipProvider delayDuration={300}>
        <Tooltip>
          <TooltipTrigger asChild>
            <div
              className="flex flex-col px-2 py-1 border rounded-md hover:bg-muted cursor-pointer transition-colors mt-1"
              draggable={canDrag}
              onClick={handleItemClick}
              onDragStart={handleDragStart}
              onDragEnd={handleDragEnd}
            >
              <span className="text-sm font-medium">{displayLabel}</span>
              {/* Tampilkan token Handlebar */}
              {!(
                variable.type === "doc" ||
                variable.type === "docInfo" ||
                variable.type === "company"
              ) && (
                <span className="text-xs text-muted-foreground truncate">
                  <code>{handlebarToken}</code>
                </span>
              )}
            </div>
          </TooltipTrigger>
          {/* Requirement 1.7: Tampilkan token Handlebar di tooltip saat hover */}
          {!(
            variable.type === "doc" ||
            variable.type === "docInfo" ||
            variable.type === "company"
          ) && (
            <TooltipContent side="left" className="max-w-xs">
              <div className="space-y-1">
                <p className="font-medium text-xs">{displayLabel}</p>
                <code className="text-xs block bg-muted px-1.5 py-0.5 rounded">
                  {isFormattableType(variable.type)
                    ? getFormattedHandlebarToken(variable, fullKey)
                    : handlebarToken}
                </code>
              </div>
            </TooltipContent>
          )}
        </Tooltip>
      </TooltipProvider>
    );
  }

  // Requirement 13.1, 13.2, 13.3: Sembunyikan kolom nested untuk tipe "relations",
  // pertahankan collapsible untuk "relation", "data", dan "preferences".
  const isRelationsMany = variable.type === "relations";

  // Item relasi dengan kolom nested yang bisa di-collapse
  return (
    <Collapsible className="mt-1" open={isOpen} onOpenChange={handleOpenChange}>
      <TooltipProvider delayDuration={300}>
        <Tooltip>
          <TooltipTrigger asChild>
            <div
              className={cn(
                "flex w-full items-stretch rounded-md border transition-colors",
                "hover:bg-muted",
              )}
            >
              {/* Sembunyikan chevron untuk tipe "relations" (many) - Requirement 13.1 */}
              {!isRelationsMany && (
                <Button
                  variant={null}
                  size={null}
                  type="button"
                  onClick={toggleOpenState}
                  className={cn(
                    "justify-center gap-0 font-normal",
                    "flex h-10 w-9 items-center justify-center rounded-l-md border-r border-border/60",
                    "text-muted-foreground transition-colors hover:text-foreground",
                  )}
                >
                  <ChevronRight
                    className={cn(
                      "h-4 w-4 transition-transform duration-200",
                      isOpen && "rotate-90",
                    )}
                  />
                </Button>
              )}

              <Button
                variant={null}
                size={null}
                type="button"
                draggable={canDrag}
                onDragStart={handleDragStart}
                onDragEnd={handleDragEnd}
                onClick={handleItemClick}
                className={cn(
                  "items-stretch gap-0 font-normal whitespace-normal",
                  "flex min-w-0 flex-1 flex-col justify-center px-2 py-1 text-left",
                  isRelationsMany && "rounded-l-md",
                )}
              >
                <span className="truncate text-sm font-medium">
                  {displayLabel}
                </span>
                {!(
                  variable.type === "doc" ||
                  variable.type === "docInfo" ||
                  variable.type === "company"
                ) && (
                  <span className="truncate text-xs text-muted-foreground">
                    <code>{handlebarToken}</code>
                  </span>
                )}
              </Button>
            </div>
          </TooltipTrigger>
          {/* Requirement 1.7: Tooltip dengan info token untuk relasi */}
          {!(
            variable.type === "doc" ||
            variable.type === "docInfo" ||
            variable.type === "company"
          ) && (
            <TooltipContent side="left" className="max-w-xs">
              <div className="space-y-1">
                <p className="font-medium text-xs">{displayLabel}</p>
                <code className="text-xs block bg-muted px-1.5 py-0.5 rounded">
                  {handlebarToken}
                </code>
                <p className="text-xs text-muted-foreground">
                  {variable.type === "relations"
                    ? t("core.printTemplate.editor.relations_tooltip")
                    : t("core.printTemplate.editor.relation_tooltip")}
                </p>
              </div>
            </TooltipContent>
          )}
        </Tooltip>
      </TooltipProvider>

      {/* Sembunyikan CollapsibleContent untuk tipe "relations" (many) - Requirement 13.1 */}
      {/* Pertahankan collapsible untuk "relation", "data", "preferences" - Requirement 13.2 */}
      {!isRelationsMany && (
        <CollapsibleContent className="pl-4 mt-1 border-l border-muted-foreground/25">
          {isLoadingColumns && (
            <p className="px-2 py-1 text-xs text-muted-foreground">
              {t("core.printTemplate.editor.loading_columns")}
            </p>
          )}

          {columnsError && (
            <p className="px-2 py-1 text-xs text-destructive">{columnsError}</p>
          )}

          {nestedColumns.map((sub) => {
            const parentType =
              variable.type === "doc" ||
              variable.type === "docInfo" ||
              variable.type === "company"
                ? variable.type
                : variable.parentType;

            return (
              <VariableItem
                key={`${fullKey}.${sub.name}`}
                path={
                  variable.type === "doc" ||
                  variable.type === "docInfo" ||
                  variable.type === "company"
                    ? ""
                    : fullKey
                }
                parentType={parentType}
                titleTransLookup={titleTransLookup}
                {...sub}
              />
            );
          })}
        </CollapsibleContent>
      )}
    </Collapsible>
  );
}

export default VariableItem;
