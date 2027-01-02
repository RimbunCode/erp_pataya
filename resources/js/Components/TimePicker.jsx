import { useEffect, useState } from "react";
import { setHours, setMinutes } from "date-fns";
import { ClockIcon } from "lucide-react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { Button } from "@/Components/ui/button";
import { DaySelectorTimePicker } from "@/Components/ui/date-selector";
import { Input } from "@/Components/ui/input";
import {
  Popover,
  PopoverContent,
  PopoverTrigger,
} from "@/Components/ui/popover";
import submitImplicitly from "@/lib/submitImplicitly";
import { cn } from "@/lib/utils";

// "9:05", "0905", "09.05" -> "09:05"; "" tetap ""; selain itu null (tidak sah).
function parseTime(text) {
  const trimmed = text.trim();
  if (trimmed === "") return "";
  const match = /^(\d{1,2})[:.]?(\d{2})$/.exec(trimmed);
  if (!match || Number(match[1]) > 23 || Number(match[2]) > 59) return null;
  return `${match[1].padStart(2, "0")}:${match[2]}`;
}

const pad = (number) => String(number).padStart(2, "0");

/**
 * Pemilih jam 24 jam: bisa diketik atau dipilih dari popover.
 * @param {object} props
 * @param props.id
 * @param {string} [props.value] "HH:mm" atau kosong
 * @param {(value: string) => void} [props.onValueChange] hanya dipanggil bila nilai berubah
 * @param props.className
 * @param props.disabled
 * @param props.readOnly
 * @param props.required
 * @param props.modal
 * @param props."aria-label"
 * @returns {import("react").JSX.Element}
 */
export default function TimePicker({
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
  const current = value ?? "";
  const [draft, setDraft] = useState(current);
  const [open, setOpen] = useState(false);
  useEffect(() => setDraft(current), [current]);

  const emit = (next) => {
    setDraft(next);
    if (next !== current) onValueChange?.(next);
  };
  const commit = () => {
    if (draft === current) return;
    emit(parseTime(draft) ?? current);
  };

  const [hour, minute] = current.split(":").map(Number);
  const picked = current
    ? setMinutes(setHours(new Date(), hour), minute)
    : undefined;

  return (
    <div className={cn("relative w-full", className)}>
      <Input
        id={id}
        aria-label={ariaLabel}
        className="pr-8"
        inputMode="numeric"
        placeholder="HH:mm"
        value={draft}
        disabled={disabled}
        readOnly={readOnly}
        required={required}
        onChange={(event) => {
          const text = event.target.value;
          // Jam yang sudah lengkap langsung dikirim, agar induk tidak memegang nilai lama saat Enter/klik tombol.
          if (/^\d{2}:\d{2}$/.test(text) && parseTime(text)) emit(text);
          else setDraft(text);
        }}
        onBlur={commit}
        onKeyDown={(event) => {
          // Tidak ada ketikan baru: Enter mengirim form seperti biasa.
          if (event.key !== "Enter" || draft === current) return;
          event.preventDefault();
          const readable = parseTime(draft) !== null;
          commit();
          // Ditunda satu tick agar nilai baru sudah masuk state form; ketikan yang tidak terbaca tidak dikirim.
          const { form } = event.currentTarget;
          if (form && readable) setTimeout(() => submitImplicitly(form));
        }}
      />
      <Popover open={open} onOpenChange={setOpen} modal={modal}>
        <PopoverTrigger asChild>
          <Button
            type="button"
            variant="ghost"
            size="icon"
            className="absolute right-1 top-1 size-6"
            aria-label={t("core.form.time")}
            disabled={disabled || readOnly}
          >
            <ClockIcon className="size-3.5" />
          </Button>
        </PopoverTrigger>
        <PopoverContent className="w-auto p-2" align="start">
          <DaySelectorTimePicker
            className="h-48"
            value={picked}
            onChange={(date) =>
              emit(`${pad(date.getHours())}:${pad(date.getMinutes())}`)
            }
          />
        </PopoverContent>
      </Popover>
    </div>
  );
}
