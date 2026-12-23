import { usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { formatIsoDate } from "@/lib/utils";

import { FormPageContent } from "@/Pages/Core/FormPage";
import { formatAmount } from "./formatAmount";

function Note({ children, role = "status" }) {
  return (
    <p role={role} className="px-1 py-1 text-sm text-muted-foreground">
      {children}
    </p>
  );
}

function ActiveSummary({ active, t, numberFormat }) {
  const { currentLocale } = useLaravelReactI18n();
  return (
    <dl
      className="grid grid-cols-2 gap-x-4 gap-y-1 px-1 py-1 text-sm md:grid-cols-5"
      data-testid="tax-invoice-active"
    >
      <div>
        <dt className="text-muted-foreground">
          {t("finances.taxInvoice.panel.columns.serial")}
        </dt>
        <dd className="font-medium">{active.serial_number}</dd>
      </div>
      <div>
        <dt className="text-muted-foreground">
          {t("finances.taxInvoice.panel.columns.code")}
        </dt>
        <dd>{active.transaction_code}</dd>
      </div>
      <div>
        <dt className="text-muted-foreground">
          {t("finances.taxInvoice.panel.columns.date")}
        </dt>
        <dd>{formatIsoDate(active.tax_invoice_date, currentLocale?.())}</dd>
      </div>
      <div>
        <dt className="text-muted-foreground">
          {t("finances.taxInvoice.panel.columns.dpp")}
        </dt>
        <dd className="tabular-nums">
          {formatAmount(active.dpp_amount, numberFormat)}
        </dd>
      </div>
      <div>
        <dt className="text-muted-foreground">
          {t("finances.taxInvoice.panel.columns.ppn")}
        </dt>
        <dd className="tabular-nums">
          {formatAmount(active.ppn_amount, numberFormat)}
        </dd>
      </div>
    </dl>
  );
}

function HistoryTable({ rows, t, numberFormat }) {
  const { currentLocale } = useLaravelReactI18n();
  return (
    <div className="overflow-x-auto px-1 py-1">
      <table className="w-full text-sm" data-testid="tax-invoice-history">
        <thead>
          <tr className="border-b text-left">
            {["serial", "kind", "status", "date", "dpp", "ppn", "reason"].map(
              (column) => (
                <th key={column} scope="col" className="px-3 py-2 font-medium">
                  {t(`finances.taxInvoice.panel.columns.${column}`)}
                </th>
              ),
            )}
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr
              key={row.id}
              className="border-b align-top last:border-0"
              data-testid="tax-invoice-history-row"
            >
              <td className="px-3 py-2">
                <span className="font-medium">{row.serial_number}</span>
                {row.invoice_code && (
                  <p className="text-xs text-muted-foreground">
                    {t("finances.taxInvoice.panel.other_invoice", {
                      invoice: row.invoice_code,
                    })}
                  </p>
                )}
                {row.replaces_serial && (
                  <p className="text-xs text-muted-foreground">
                    {t("finances.taxInvoice.panel.replaces", {
                      serial: row.replaces_serial,
                    })}
                  </p>
                )}
                {row.replaced_by_serial && (
                  <p className="text-xs text-muted-foreground">
                    {t("finances.taxInvoice.panel.replaced_by", {
                      serial: row.replaced_by_serial,
                    })}
                  </p>
                )}
              </td>
              <td className="px-3 py-2">
                {t(`finances.taxInvoice.kind.${row.kind}`)}
              </td>
              <td className="px-3 py-2">
                {t(`finances.taxInvoice.status.${row.status}`)}
              </td>
              <td className="px-3 py-2">
                {formatIsoDate(row.tax_invoice_date, currentLocale?.())}
              </td>
              <td className="px-3 py-2 tabular-nums">
                {formatAmount(row.dpp_amount, numberFormat)}
              </td>
              <td className="px-3 py-2 tabular-nums">
                {formatAmount(row.ppn_amount, numberFormat)}
              </td>
              <td className="px-3 py-2">{row.reason}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/**
 * Panel baca-saja "Faktur Pajak" pada halaman detail Sales/Purchase Invoice (spek finance-tax-invoice-issue, Requirement 6.3):
 * Faktur Pajak aktif dan riwayat (keluaran), atau data masukan. Hanya menampilkan nilai dari prop `taxInvoice` server.
 * @param {{isNew?: boolean}} props
 * @returns {import("react").JSX.Element | null}
 */
export default function TaxInvoicePanel({ isNew = false }) {
  const { t } = useLaravelReactI18n();
  const { taxInvoice: panel, preferences } = usePage().props;
  const numberFormat = preferences?.default_number_format;

  if (isNew || !panel) {
    return null;
  }

  const history = panel.history ?? [];

  return (
    <FormPageContent
      value="detail"
      title={t("finances.taxInvoice.title")}
      collapsible
    >
      <div className="space-y-1">
        {panel.legacy_serial && (
          <Note role="note">
            {t("finances.taxInvoice.panel.legacy", {
              serial: panel.legacy_serial,
            })}
          </Note>
        )}
        {panel.active ? (
          <ActiveSummary
            active={panel.active}
            t={t}
            numberFormat={numberFormat}
          />
        ) : (
          !panel.legacy_serial && (
            <Note>{t("finances.taxInvoice.panel.none")}</Note>
          )
        )}
        {history.length > 0 && (
          <HistoryTable rows={history} t={t} numberFormat={numberFormat} />
        )}
      </div>
    </FormPageContent>
  );
}
