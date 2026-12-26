import { useMemo, useState } from "react";
import { CalendarIcon, XIcon } from "lucide-react";
import { usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import {
  buildPeriodI18nLabels,
  buildReuiDateI18n,
} from "@/Components/Table/Filter/periodParsing";
import { Button } from "@/Components/ui/button";
import { DateSelector } from "@/Components/ui/date-selector";
import {
  Popover,
  PopoverContent,
  PopoverTrigger,
} from "@/Components/ui/popover";
import { cn, getLocaleDate } from "@/lib/utils";

const PERIOD_TYPES = ["month"];

/**
 * Pemilih bulan.
 * @param {object} props
 * @param props.id
 * @param {string} [props.value] "YYYY-MM" atau kosong
 * @param {(value: string) => void} [props.onValueChange] hanya dipanggil bila nilai berubah
 * @param props.className
 * @param props.disabled
 * @param props.readOnly
 * @param props.required
 * @param props.modal
 * @param props."aria-label"
 * @returns {import("react").JSX.Element}
 */
export default function MonthPicker({
  id,
  value,
  onValueChange,
  className,
  disabled,
  readOnly,
  required,
  modal = false,
  "aria-label": ariaLabel,
}) {
  const { t } = useLaravelReactI18n();
  const lang = usePage().props.lang;
  const [open, setOpen] = useState(false);
  const current = value ?? "";

  const labels = useMemo(
    () => buildPeriodI18nLabels({ t, dateLocale: getLocaleDate(lang) }),
    [t, lang],
  );
  const i18n = useMemo(
    () => buildReuiDateI18n({ t, i18nLabels: labels }),
    [t, labels],
  );
  // Identitas harus tetap: DateSelector menyalin ulang `value` tiap kali objeknya berganti.
  const selected = useMemo(() => {
    if (!current) return undefined;
    const [year, month] = current.split("-").map(Number);
    return { period: "month", operator: "is", year, month: month - 1 };
  }, [current]);

  const handleChange = ({ year, month }) => {
    if (year === undefined || month === undefined) return;
    const next = `${year}-${String(month + 1).padStart(2, "0")}`;
    if (next === current) return;
    onValueChange?.(next);
    setOpen(false);
  };

  const locked = disabled || readOnly;
  const thisYear = new Date().getFullYear();
  const selectedYear = selected?.year ?? thisYear;

  return (
    <div className={cn("relative w-full", className)}>
      <Popover open={open} onOpenChange={setOpen} modal={modal}>
        <PopoverTrigger asChild>
          <Button
            id={id}
            type="button"
            variant="outline"
            mode="input"
            placeholder={!selected}
            className="w-full bg-muted"
            aria-label={ariaLabel}
            aria-required={required || undefined}
            disabled={locked}
          >
            <CalendarIcon />
            {selected
              ? `${labels.months[selected.month]} ${selected.year}`
              : t("core.datatable.filter.period.unit.month")}
          </Button>
        </PopoverTrigger>
        <PopoverContent
          className="w-auto p-2"
          align="start"
          onOpenAutoFocus={(event) => {
            const pressed = event.currentTarget.querySelector(
              '[aria-pressed="true"]',
            );
            if (!pressed) return;
            event.preventDefault();
            pressed.focus();
          }}
        >
          <DateSelector
            value={selected}
            onChange={handleChange}
            periodTypes={PERIOD_TYPES}
            defaultPeriodType="month"
            presetMode="is"
            allowRange={false}
            // Tahun sekarang selalu ada di daftar, sejauh apa pun bulan yang terpilih.
            minYear={Math.min(selectedYear, thisYear) - 5}
            maxYear={Math.max(selectedYear, thisYear) + 5}
            i18n={i18n}
          />
        </PopoverContent>
      </Popover>
      {selected && !locked && !required && (
        <Button
          type="button"
          variant="ghost"
          size="icon"
          className="absolute right-1 top-1 size-6"
          aria-label={t("core.datatable.clear_selection")}
          onClick={() => onValueChange?.("")}
        >
          <XIcon className="size-3" />
        </Button>
      )}
    </div>
  );
}
