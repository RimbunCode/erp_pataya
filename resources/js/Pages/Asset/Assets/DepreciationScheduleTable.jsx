import { usePage } from "@inertiajs/react";
import { format } from "date-fns";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { formatNumber } from "@/lib/numberFormat";
import { getLocaleDate } from "@/lib/utils";

/** Jadwal penyusutan baca-saja pada rincian aset. */
export default function DepreciationScheduleTable() {
  const { depreciationSchedules = [], preferences } = usePage().props;
  const { t, currentLocale } = useLaravelReactI18n();
  if (!depreciationSchedules.length) return null;

  const amount = (value) =>
    formatNumber(value, {
      full: true,
      numberFormat: preferences?.default_number_format,
    });
  const locale = getLocaleDate(currentLocale?.());

  return (
    <div className="overflow-x-auto md:col-span-2">
      <table className="w-full text-sm">
        <caption className="pb-2 font-medium text-left">
          {t("asset.asset.schedule.title")}
        </caption>
        <thead>
          <tr className="border-b">
            {["date", "amount", "accumulated", "status"].map((column) => (
              <th key={column} className="px-2 py-1 text-left">
                {t(`asset.asset.schedule.${column}`)}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {depreciationSchedules.map((row) => (
            <tr key={row.id} className="border-b border-muted-foreground/25">
              <td className="px-2 py-1">
                {format(new Date(`${row.schedule_date}T00:00:00`), "PP", {
                  locale,
                })}
              </td>
              <td className="px-2 py-1">{amount(row.depreciation_amount)}</td>
              <td className="px-2 py-1">{amount(row.accumulated)}</td>
              <td className="px-2 py-1">
                {row.status
                  ? t(`status.${row.status}`)
                  : t("asset.asset.schedule.not_posted")}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
