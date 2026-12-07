import { useLaravelReactI18n } from "laravel-react-i18n";

import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import Link from "@/Components/Link";
import { cn } from "@/lib/utils";

const MAX_LISTED_VALUES = 20;

/** Kelas warna lencana status hasil pemeriksaan (lulus, peringatan, gagal). */
export const STATUS_CLASS = {
  pass: "border-transparent bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-300",
  warn: "border-transparent bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200",
  fail: "border-transparent bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300",
};

/**
 * Nilai rincian sebagai teks: skalar apa adanya, daftar digabung (dibatasi). Rincian dari server hanya berisi hitungan
 * dan id contoh; React meng-escape semuanya.
 * @param {unknown} value
 * @returns {string}
 */
function formatDetailValue(value) {
  if (Array.isArray(value)) {
    const shown = value.slice(0, MAX_LISTED_VALUES).map(String).join(", ");

    return value.length > MAX_LISTED_VALUES
      ? `${shown}, +${value.length - MAX_LISTED_VALUES}`
      : shown;
  }
  if (value !== null && typeof value === "object") {
    return Object.entries(value)
      .map(([key, entry]) => `${key}: ${String(entry)}`)
      .join(", ");
  }

  return String(value ?? "");
}

/**
 * Satu hasil pemeriksaan: nama, tingkat (blocking atau peringatan), status, pesan, petunjuk, rincian, tautan ke daftar
 * penyebab, dan catatan override. Tombol Override hanya untuk warning yang belum di-override pada putaran yang segar.
 * @param {object} props
 * @param {object} props.item item hasil dari server
 * @param {boolean} props.canOverride boleh meng-override warning (izin dan keadaan putaran/periode)
 * @param {(item: object) => void} props.onOverride
 * @returns {import("react").JSX.Element}
 */
export default function CheckItem({ item, canOverride, onOverride }) {
  const { t } = useLaravelReactI18n();
  const details = Object.entries(item.details ?? {});
  const overridable =
    canOverride &&
    item.severity === "warning" &&
    item.status === "warn" &&
    !item.overridden;

  return (
    <li
      className="grid gap-2 rounded-md border p-3"
      data-testid="check-item"
      data-check={item.check_key}
    >
      <div className="flex flex-wrap items-center gap-2">
        <span className="font-medium">{item.name}</span>
        <Badge variant="outline">
          {t(`finances.periodClose.severity.${item.severity}`)}
        </Badge>
        <Badge
          className={cn(STATUS_CLASS[item.status])}
          data-testid="check-status"
        >
          {t(`finances.periodClose.status.${item.status}`)}
        </Badge>
        {overridable && (
          <Button
            type="button"
            variant="outline"
            size="sm"
            className="ml-auto"
            onClick={() => onOverride(item)}
          >
            {t("finances.periodClose.actions.override")}
            <span className="sr-only"> {item.name}</span>
          </Button>
        )}
      </div>

      <p className="text-sm">{item.message}</p>

      {item.hint && (
        <p className="text-sm text-muted-foreground" data-testid="check-hint">
          {item.hint}
        </p>
      )}

      {item.links?.length > 0 && (
        <ul className="flex flex-wrap gap-3 text-sm">
          {item.links.map((link) => (
            <li key={link.url}>
              <Link href={link.url} className="underline">
                {link.label}
              </Link>
            </li>
          ))}
        </ul>
      )}

      {details.length > 0 && (
        <details className="text-sm text-muted-foreground">
          <summary className="cursor-pointer">
            {t("finances.periodClose.checklist.details")}
          </summary>
          <dl className="mt-1 grid gap-1">
            {details.map(([key, value]) => (
              <div key={key} className="flex flex-wrap gap-2">
                <dt className="font-medium">{key.replaceAll("_", " ")}</dt>
                <dd className="break-all">{formatDetailValue(value)}</dd>
              </div>
            ))}
          </dl>
        </details>
      )}

      {item.overridden && (
        <p
          className="text-sm text-muted-foreground"
          data-testid="check-overridden"
        >
          {item.overridden_by
            ? t("finances.periodClose.checklist.overridden", {
                user: item.overridden_by,
                reason: item.override_reason ?? "",
              })
            : t("finances.periodClose.checklist.overridden_anon", {
                reason: item.override_reason ?? "",
              })}
        </p>
      )}
    </li>
  );
}
