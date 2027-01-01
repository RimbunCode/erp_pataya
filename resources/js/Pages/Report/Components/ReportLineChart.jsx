import {
  CartesianGrid,
  Line,
  LineChart,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from "recharts";

import { formatNumber } from "@/lib/numberFormat";
import { formatIsoDate } from "@/lib/utils";
import { usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

// Grafik garis satu seri per tanggal (Req 1.2). Rentang tanpa data menampilkan
// keterangan, bukan grafik kosong yang membingungkan.
export default function ReportLineChart({ title, series = [], valueLabel }) {
  const { t, currentLocale } = useLaravelReactI18n();
  const locale = currentLocale?.();
  const { preferences } = usePage().props;
  const numberFormat = preferences?.default_number_format;
  const multiYear =
    new Set(
      series
        .map((point) => String(point?.date ?? "").slice(0, 4))
        .filter(Boolean),
    ).size > 1;
  const axisPattern = multiYear ? "d MMM yy" : "d MMM";

  return (
    <div className="flex flex-col gap-2 rounded-lg border bg-card p-4">
      <div className="text-sm font-medium">{title}</div>
      {series.length === 0 ? (
        <div className="py-12 text-center text-sm text-muted-foreground">
          {t("report.widget.chart_empty")}
        </div>
      ) : (
        <div className="h-64 w-full">
          <ResponsiveContainer width="100%" height="100%">
            <LineChart
              data={series}
              margin={{ top: 8, right: 16, left: 0, bottom: 0 }}
            >
              <CartesianGrid strokeDasharray="3 3" vertical={false} />
              <XAxis
                dataKey="date"
                tick={{ fontSize: 12 }}
                tickFormatter={(value) =>
                  formatIsoDate(value, locale, axisPattern)
                }
              />
              <YAxis
                tick={{ fontSize: 12 }}
                tickFormatter={(value) => formatNumber(value, { numberFormat })}
                width={80}
              />
              <Tooltip
                labelFormatter={(label) => formatIsoDate(label, locale)}
                formatter={(value) => [
                  formatNumber(value, { full: true, numberFormat }),
                  valueLabel,
                ]}
              />
              <Line
                type="monotone"
                dataKey="value"
                stroke="#2563eb"
                strokeWidth={2}
                dot={false}
                name={valueLabel}
              />
            </LineChart>
          </ResponsiveContainer>
        </div>
      )}
    </div>
  );
}
