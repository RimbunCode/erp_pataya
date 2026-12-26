import React, { useMemo } from "react";
import { Input } from "@/Components/ui/input";
import { useLaravelReactI18n } from "laravel-react-i18n";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/Components/ui/select";

const justifyOptions = [
  "flex-start",
  "center",
  "flex-end",
  "space-between",
  "space-around",
  "space-evenly",
];

const alignOptions = [
  "stretch",
  "flex-start",
  "center",
  "flex-end",
  "baseline",
];

function FlexLayoutControls({ component }) {
  const { t } = useLaravelReactI18n();
  const componentStyle = useMemo(
    () => component?.getStyle?.() || {},
    [component],
  );

  const updateStyle = (property, value) => {
    if (!component) {
      return;
    }

    component.setStyle({
      ...component.getStyle(),
      [property]: value,
    });
  };

  return (
    <div className="space-y-3 rounded-md border border-border/60 bg-background p-3">
      <div className="grid grid-cols-2 gap-2">
        <label className="space-y-1">
          <span className="text-[11px] font-medium text-muted-foreground">
            {t("core.printTemplate.editor.justify_content")}
          </span>
          <Select
            value={componentStyle["justify-content"] || "flex-start"}
            onValueChange={(value) => updateStyle("justify-content", value)}
          >
            <SelectTrigger
              aria-label={t("core.printTemplate.editor.justify_content")}
              className="h-8 px-2 text-xs"
            >
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {justifyOptions.map((option) => (
                <SelectItem key={option} value={option} className="text-xs">
                  {option}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </label>

        <label className="space-y-1">
          <span className="text-[11px] font-medium text-muted-foreground">
            {t("core.printTemplate.editor.align_content")}
          </span>
          <Select
            value={componentStyle["align-content"] || "stretch"}
            onValueChange={(value) => updateStyle("align-content", value)}
          >
            <SelectTrigger
              aria-label={t("core.printTemplate.editor.align_content")}
              className="h-8 px-2 text-xs"
            >
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {alignOptions.map((option) => (
                <SelectItem key={option} value={option} className="text-xs">
                  {option}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </label>

        <label className="space-y-1">
          <span className="text-[11px] font-medium text-muted-foreground">
            {t("core.printTemplate.editor.align_items")}
          </span>
          <Select
            value={componentStyle["align-items"] || "stretch"}
            onValueChange={(value) => updateStyle("align-items", value)}
          >
            <SelectTrigger
              aria-label={t("core.printTemplate.editor.align_items")}
              className="h-8 px-2 text-xs"
            >
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {alignOptions.map((option) => (
                <SelectItem key={option} value={option} className="text-xs">
                  {option}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </label>
      </div>

      <div className="grid grid-cols-2 gap-2">
        <label className="space-y-1">
          <span className="text-[11px] font-medium text-muted-foreground">
            {t("core.printTemplate.editor.column_gap")}
          </span>
          <Input
            value={componentStyle["column-gap"] || ""}
            onChange={(event) => updateStyle("column-gap", event.target.value)}
            className="h-8 text-xs"
            placeholder="12px"
          />
        </label>

        <label className="space-y-1">
          <span className="text-[11px] font-medium text-muted-foreground">
            {t("core.printTemplate.editor.row_gap")}
          </span>
          <Input
            value={componentStyle["row-gap"] || ""}
            onChange={(event) => updateStyle("row-gap", event.target.value)}
            className="h-8 text-xs"
            placeholder="8px"
          />
        </label>
      </div>
    </div>
  );
}

export default FlexLayoutControls;
