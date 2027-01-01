import React, { useEffect, useMemo, useRef, useState } from "react";
import { InputGroup } from "@/Components/ui/input-group";
import NumberInput from "@/Components/NumberInput";
import { cn } from "@/lib/utils";
import {
  Select as UISelect,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/Components/ui/select";
import {
  STYLE_MANAGER_UNIT_OPTIONS,
  combineValueUnit,
  parseValueAndUnit,
} from "../../utils/styleManagerUtils";

function UnitInputField({
  prop,
  units = STYLE_MANAGER_UNIT_OPTIONS,
  placeholder,
  compact = false,
}) {
  const defaultValue = prop.getDefaultValue?.() ?? "";
  const rawValue = prop.hasValue?.() ? prop.getValue?.() : defaultValue;
  const parsedValue = useMemo(() => parseValueAndUnit(rawValue), [rawValue]);
  const normalizedUnit = units.includes(parsedValue.unit)
    ? parsedValue.unit
    : units[0] || "px";
  const [draftNumericValue, setDraftNumericValue] = useState(
    parsedValue.numericValue,
  );
  const [draftUnit, setDraftUnit] = useState(normalizedUnit);
  const lastNumericValueRef = useRef(parsedValue.numericValue || "");
  const isAuto = draftUnit === "auto";
  const emptiedRef = useRef(false);
  // Margin, posisi, dan jarak huruf boleh negatif; ukuran dan padding tidak (W5A-25).
  const nonNegative =
    /^(min-|max-)?(width|height)$|^padding|^font-size$|^line-height$|border.*(width|radius)/.test(
      prop.getId?.() ?? "",
    );

  useEffect(() => {
    setDraftNumericValue(parsedValue.numericValue);
    setDraftUnit(normalizedUnit);

    if (parsedValue.unit !== "auto" && parsedValue.numericValue !== "") {
      lastNumericValueRef.current = parsedValue.numericValue;
    }
  }, [normalizedUnit, parsedValue.numericValue, parsedValue.unit]);

  const handleNumericChange = (nextNumericValue) => {
    setDraftNumericValue(nextNumericValue);

    // Kosong di tengah mengetik tidak ditulis: gaya jatuh ke `auto` dan isian mati (W12C-11).
    emptiedRef.current = nextNumericValue === "";
    if (emptiedRef.current) return;
    lastNumericValueRef.current = nextNumericValue;

    prop.upValue?.(combineValueUnit(nextNumericValue, draftUnit));
  };

  const handleUnitChange = (nextUnit) => {
    setDraftUnit(nextUnit);

    if (nextUnit === "auto") {
      prop.upValue?.("auto");
      return;
    }

    const nextNumericValue =
      draftNumericValue || lastNumericValueRef.current || "";
    if (draftNumericValue !== nextNumericValue) {
      setDraftNumericValue(nextNumericValue);
    }
    prop.upValue?.(combineValueUnit(nextNumericValue, nextUnit));
  };

  return (
    <InputGroup className="h-8">
      <NumberInput
        data-slot="input-group-control"
        className={cn(
          "h-8 min-w-0 flex-1 rounded-none border-0 bg-transparent text-left shadow-none focus-visible:ring-0 focus-visible:ring-offset-0",
          compact && "px-2",
        )}
        // Nilai CSS: selalu titik desimal, tanpa pemisah ribuan, dan tidak dipotong.
        groupSeparator=""
        decimalSeparator="."
        decimalScale={10}
        minDecimalScale={0}
        maxLength={null}
        allowNegativeValue={!nonNegative}
        max={10000}
        onBlur={() => {
          if (!emptiedRef.current) return;
          emptiedRef.current = false;
          prop.upValue?.(combineValueUnit("", draftUnit));
        }}
        value={draftNumericValue === "" ? null : Number(draftNumericValue)}
        disabled={isAuto}
        placeholder={placeholder ?? defaultValue}
        onValueChange={(_, { value }) => {
          // NumberInput juga melapor saat blur tanpa perubahan; jangan tulis ulang gaya.
          const same =
            value === draftNumericValue ||
            (value !== "" &&
              draftNumericValue !== "" &&
              Number(value) === Number(draftNumericValue));
          if (!same) handleNumericChange(value);
        }}
      />
      <div className={compact ? "w-[64px] shrink-0" : "w-[84px] shrink-0"}>
        <UISelect value={draftUnit} onValueChange={handleUnitChange}>
          <SelectTrigger
            className={
              compact
                ? "h-8 rounded-none border-y-0 border-r-0 border-l px-1.5 text-[11px]"
                : "h-8 rounded-none border-y-0 border-r-0 border-l px-2 text-xs"
            }
          >
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {units.map((value) => (
              <SelectItem key={value} value={value} className="text-xs">
                {value}
              </SelectItem>
            ))}
          </SelectContent>
        </UISelect>
      </div>
    </InputGroup>
  );
}

export default UnitInputField;
