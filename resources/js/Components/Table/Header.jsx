import {
  ArrowDownZA,
  ArrowUpAZ,
  Columns3,
  EllipsisVertical,
  GripVertical,
  ListRestart,
} from "lucide-react";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
} from "../ui/dropdown-menu";
import { cn, mergeRefs } from "@/lib/utils";
import { forwardRef, memo } from "react";

import { Button } from "../ui/button";
import { CSS } from "@dnd-kit/utilities";
import { DialogTrigger } from "../ui/dialog";
import { DropdownMenuTrigger } from "@radix-ui/react-dropdown-menu";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { useSortable } from "@dnd-kit/sortable";

export default memo(
  forwardRef(function Header(
    {
      id,
      title,
      titleTrans,
      name,
      isEmpty,
      tableHeight,
      onResize,
      onResetSize,
      freezeColumn,
      resizeable,
      sortable,
      setSort,
      resetSorting,
    },
    ref,
  ) {
    const { t } = useLaravelReactI18n();
    const headerTitle = title ?? t(titleTrans);
    const hasPlainTitle =
      typeof headerTitle === "string" || typeof headerTitle === "number";

    const {
      attributes,
      listeners,
      setNodeRef,
      transform,
      transition,
      isDragging,
    } = useSortable({ id: id });
    // dnd-kit hitung transform {x, y, scaleX, scaleY} dari rasio rect drag-
    // start vs saat ini. scaleX/scaleY (transform SIZE) meregangkan/
    // menyusutkan th secara visual -- di Table2, lebar kolom (grid track)
    // sendiri sudah berubah instan tiap reorder (lihat handleDragOver di
    // Table2.jsx), jadi scale dnd-kit di atas resize instan itu yang bikin
    // kolom tampak tertarik/mengecil tidak proporsional. Netralkan scale ke
    // 1, translate (posisi, x/y) tetap dipakai apa adanya.
    const style = {
      transform: CSS.Transform.toString(
        transform ? { ...transform, scaleX: 1, scaleY: 1 } : transform,
      ),
      transition,
    };

    const mouseDown = (e) => {
      onResize(e);
    };
    const doubleClick = (e) => {
      onResetSize(e);
    };
    return (
      <th
        ref={mergeRefs(setNodeRef, ref)}
        style={!freezeColumn ? style : {}}
        className="pr-3! group/header border-r border-muted-foreground/15"
      >
        <div
          className={cn(
            !freezeColumn && "-ml-5!",
            "flex min-w-0 justify-between gap-x-2 group",
          )}
        >
          <div className="flex min-w-0 flex-1 items-start">
            {!freezeColumn && (
              <button
                className="shrink-0 cursor-move "
                {...listeners}
                {...attributes}
              >
                <GripVertical className="transition-colors group-hover:text-foreground text-muted size-5" />
              </button>
            )}
            <div className="w-full min-w-0">
              {sortable ? (
                <button
                  type="button"
                  className="flex w-full min-w-0 items-start text-left hover:underline gap-x-2 [&>svg]:size-5 [&>svg]:mt-0.5 [&>svg]:shrink-0"
                  onClick={() => setSort(name)}
                >
                  {hasPlainTitle ? (
                    <span
                      className="min-w-0 max-w-full overflow-hidden text-ellipsis whitespace-normal break-normal"
                      title={String(headerTitle)}
                    >
                      {headerTitle}
                    </span>
                  ) : (
                    headerTitle
                  )}
                </button>
              ) : hasPlainTitle ? (
                <span
                  className="min-w-0 max-w-full overflow-hidden text-ellipsis whitespace-normal break-normal"
                  title={String(headerTitle)}
                >
                  {headerTitle}
                </span>
              ) : (
                headerTitle
              )}
            </div>
          </div>
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button variant="ghost" size="sm" className="px-1! py-1! ">
                <EllipsisVertical />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" side="bottom">
              {sortable && (
                <>
                  <DropdownMenuItem onClick={() => setSort(name, "asc")}>
                    <ArrowUpAZ absoluteStrokeWidth />
                    {t("core.datatable.sorting.sort_ascending")}
                  </DropdownMenuItem>
                  <DropdownMenuItem onClick={() => setSort(name, "desc")}>
                    <ArrowDownZA />
                    {t("core.datatable.sorting.sort_descending")}
                  </DropdownMenuItem>
                  <DropdownMenuItem onClick={resetSorting}>
                    <ListRestart />
                    {t("core.datatable.sorting.reset_sorting")}
                  </DropdownMenuItem>
                </>
              )}
              <DialogTrigger asChild>
                <DropdownMenuItem>
                  <Columns3 />
                  {t("core.datatable.columns.trigger")}
                </DropdownMenuItem>
              </DialogTrigger>
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
        <div
          style={{ height: tableHeight }}
          onMouseDown={(e) => {
            e.stopPropagation();
            if (resizeable) mouseDown(e);
          }}
          onDoubleClick={(e) => {
            e.stopPropagation();
            if (resizeable) doubleClick(e);
          }}
          className={cn(
            isDragging ? "opacity-0" : "opacity-100",
            resizeable ? "cursor-col-resize" : "cursor-default",
            isEmpty ? "h-[40px]!" : "",
            `flex transition-opacity justify-center items-center absolute w-4 -right-2 top-0 z-1 group`,
          )}
        >
          {/* Garis permanen antar-kolom sekarang border-r asli di th/td (lihat
              table.css) -- biar ikut alur dokumen & tak "nabrak" row group
              (td row group cuma 1 sel yg span semua kolom, otomatis tanpa
              border internal). Div ini transparan saat idle, cuma dipakai
              utk feedback hover/drag resize handle. */}
          <div
            className={cn(
              resizeable
                ? "border-transparent group-hover:border-muted-foreground group-active:border-foreground group-active:border-r-[3px]"
                : "border-transparent",
              "h-full w-px border-r",
            )}
          ></div>
        </div>
      </th>
    );
  }),
);
