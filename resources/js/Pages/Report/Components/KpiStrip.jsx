import { usePage } from "@inertiajs/react";

import { formatNumber as formatCount } from "@/Components/NumberInput/formatNumber";
import { parseNumberFormat } from "@/Components/NumberInput/parseNumberFormat";
import { formatNumber } from "@/lib/numberFormat";

import { formatAmount } from "./formatAmount";

// `amount` = uang laporan keuangan dari string desimal server (tanpa lewat Number).
function formatValue(item, numberFormat) {
  // Jumlah (bukan uang): pemisah ikut format perusahaan, tanpa desimal paksaan.
  if (item.type === "number") {
    const { groupSeparator, decimalSeparator } =
      parseNumberFormat(numberFormat);
    return formatCount(Math.round(Number(item.value) * 100) / 100, {
      groupSeparator,
      decimalSeparator,
    });
  }
  if (item.type === "amount") {
    return formatAmount(item.value, numberFormat);
  }
  return formatNumber(item.value, { full: true, numberFormat });
}

// Strip angka ringkasan di atas tabel laporan. Item yang tidak dikirim backend
// tidak ditampilkan (Req 3.5), jadi tidak ada nol yang menyesatkan. Item hasil hitung ulang
// diberi penanda (Req 5.7).
export default function KpiStrip({ items = [] }) {
  const { preferences } = usePage().props;
  const numberFormat = preferences?.default_number_format;

  if (items.length === 0) {
    return null;
  }

  return (
    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
      {items.map((item) => (
        <div
          key={item.key}
          className="min-w-0 rounded-lg border bg-card p-3 sm:p-4"
        >
          <div className="text-sm text-muted-foreground">{item.label}</div>
          <div className="text-base sm:text-xl font-semibold tabular-nums wrap-break-word">
            {formatValue(item, numberFormat)}
          </div>
          {item.recounted && (
            <div className="text-xs text-muted-foreground">Dihitung ulang</div>
          )}
        </div>
      ))}
    </div>
  );
}
