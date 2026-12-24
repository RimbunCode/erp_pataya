import { useState } from "react";
import { Deferred, router, usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import { formatIsoDate } from "@/lib/utils";

import Link from "@/Components/Link";
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/Components/ui/alert-dialog";
import { Button } from "@/Components/ui/button";
import { Skeleton } from "@/Components/ui/skeleton";
import { gooeyToast as toast } from "@/lib/gooeyToast";
import { FormPageContent } from "@/Pages/Core/FormPage";

import AllocationDialog from "./AllocationDialog";
import { SHOW_ROUTES, trimRate } from "./settlement";
import useAmountFormat from "./useAmountFormat";

const LABEL = "finances.paymentAllocation.ui";
const COLUMNS = "finances.paymentAllocation.columns";

function Note({ children }) {
  return (
    <p role="status" className="px-1 py-1 text-sm text-muted-foreground">
      {children}
    </p>
  );
}

function Head({ children, className = "" }) {
  return (
    <th scope="col" className={`px-3 py-2 font-medium ${className}`}>
      {children}
    </th>
  );
}

function RecordLink({ record }) {
  if (!record) return "-";
  const label = record.code ?? record.id;
  if (!record.type) return label;

  return (
    <Link
      href={window.route(SHOW_ROUTES[record.type], record.id)}
      className="text-blue-800 hover:underline dark:text-blue-200"
    >
      {label}
    </Link>
  );
}

function Rows({ panel, onReverse }) {
  const { t, currentLocale } = useLaravelReactI18n();
  const amount = useAmountFormat();

  return (
    <div
      data-testid="allocation-rows-scroll"
      className="w-full max-w-full min-w-0 overflow-x-auto px-1 py-1"
    >
      <table
        className="w-full text-sm whitespace-nowrap"
        aria-label={t(`${LABEL}.panel.title`)}
      >
        <thead>
          <tr className="border-b text-left">
            <Head>{t(`${COLUMNS}.kind`)}</Head>
            <Head>{t(`${LABEL}.panel.from`)}</Head>
            <Head>{t(`${LABEL}.panel.to`)}</Head>
            <Head>{t(`${COLUMNS}.allocated_at`)}</Head>
            <Head className="text-right">
              {t(`${COLUMNS}.allocated_amount`)}
            </Head>
            <Head className="text-right">{t(`${COLUMNS}.payment_amount`)}</Head>
            <Head className="text-right">{t(`${LABEL}.panel.rates`)}</Head>
            <Head className="text-right">{t(`${COLUMNS}.realized_fx`)}</Head>
            <Head>{t(`${COLUMNS}.journal`)}</Head>
            <Head>{t(`${COLUMNS}.status`)}</Head>
          </tr>
        </thead>
        <tbody>
          {panel.rows.map((row) => (
            <tr key={row.id} className="border-b align-top last:border-0">
              <td className="px-3 py-2">
                {t(`${COLUMNS}.kind.options.${row.kind}`)}
              </td>
              <td className="px-3 py-2">
                <RecordLink record={row.payment ?? row.source} />
              </td>
              <td className="px-3 py-2">
                <RecordLink record={row.target} />
              </td>
              <td className="px-3 py-2">
                {formatIsoDate(row.allocated_at, currentLocale?.())}
                {row.reversed_at && (
                  <p className="text-xs text-muted-foreground">
                    {t(`${COLUMNS}.reversed_at`)}:{" "}
                    {formatIsoDate(row.reversed_at, currentLocale?.())}
                  </p>
                )}
              </td>
              <td className="px-3 py-2 text-right">
                {amount(row.allocated_amount, row.currency_code)}
              </td>
              <td className="px-3 py-2 text-right">
                {amount(row.payment_amount, row.payment_currency_code)}
              </td>
              <td className="px-3 py-2 text-right">
                {trimRate(row.invoice_rate) || "-"} /{" "}
                {trimRate(row.payment_rate) || "-"}
              </td>
              <td className="px-3 py-2 text-right">
                {amount(row.realized_fx, panel.base_currency_code)}
              </td>
              <td className="px-3 py-2">
                {row.journal ? (
                  <Link
                    href={window.route("journals.show", row.journal.id)}
                    className="text-blue-800 hover:underline dark:text-blue-200"
                  >
                    {row.journal.code}
                  </Link>
                ) : (
                  "-"
                )}
              </td>
              <td className="px-3 py-2">
                {t(`${COLUMNS}.status.options.${row.status}`)}
                {row.can_reverse && (
                  <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    className="ml-2"
                    aria-label={`${t(`${LABEL}.panel.reverse`)} ${row.target?.code ?? row.id}`}
                    onClick={() => onReverse(row)}
                  >
                    {t(`${LABEL}.panel.reverse`)}
                  </Button>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function Journals({ journals }) {
  const { t, currentLocale } = useLaravelReactI18n();
  if (!journals?.length) return null;

  return (
    <div className="px-1 py-1 text-sm">
      <p className="font-medium">{t(`${LABEL}.panel.journals`)}</p>
      <ul aria-label={t(`${LABEL}.panel.journals`)}>
        {journals.map((journal) => (
          <li key={journal.id}>
            <Link
              href={window.route("journals.show", journal.id)}
              className="text-blue-800 hover:underline dark:text-blue-200"
            >
              {journal.code ?? journal.id}
            </Link>{" "}
            <span className="text-muted-foreground">
              {formatIsoDate(journal.transaction_date, currentLocale?.())}
              {journal.status &&
                ` · ${t(`finances.journal.columns.status.options.${journal.status}`)}`}
            </span>
          </li>
        ))}
      </ul>
    </div>
  );
}

function ReverseDialog({ row, onClose }) {
  const { t } = useLaravelReactI18n();
  const reverse = () => {
    router.post(
      window.route("paymentAllocations.reverse", row.id),
      {},
      {
        preserveScroll: true,
        onError: (errors) => toast.error(Object.values(errors)[0]),
        onFinish: onClose,
      },
    );
  };

  return (
    <AlertDialog
      open={Boolean(row)}
      onOpenChange={(open) => !open && onClose()}
    >
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>
            {t(`${LABEL}.panel.reverse_title`)}
          </AlertDialogTitle>
          <AlertDialogDescription>
            {t(`${LABEL}.panel.reverse_description`)}
          </AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel type="button">
            {t(`${LABEL}.close`)}
          </AlertDialogCancel>
          <AlertDialogAction type="button" onClick={reverse}>
            {t(`${LABEL}.panel.reverse`)}
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}

function PanelBody({ panel, documentType, documentId }) {
  const { t } = useLaravelReactI18n();
  const amount = useAmountFormat();
  const [mode, setMode] = useState(null);
  const [reversing, setReversing] = useState(null);

  if (!panel) return <Note>{t(`${LABEL}.load_failed`)}</Note>;
  if (panel.forbidden) return <Note>{t(`${LABEL}.forbidden`)}</Note>;
  const actions = ["advance", "credit"].filter((name) => panel[name]);

  return (
    <div className="min-w-0 max-w-full space-y-2">
      {actions.map((name) => (
        <div key={name} className="flex flex-wrap items-center gap-2 px-1">
          <span className="text-sm">
            {t(`${LABEL}.${name}.available`)}{" "}
            {amount(panel[name].available, panel[name].currency_code)}
          </span>
          <Button type="button" size="sm" onClick={() => setMode(name)}>
            {t(`${LABEL}.${name}.title`)}
          </Button>
        </div>
      ))}
      {panel.rows.length === 0 ? (
        <Note>{t(`${LABEL}.panel.empty`)}</Note>
      ) : (
        <>
          <Rows panel={panel} onReverse={setReversing} />
          <p className="px-1 text-sm">
            {t(`${LABEL}.panel.total_realized_fx`)}{" "}
            {amount(panel.total_realized_fx, panel.base_currency_code)}
          </p>
        </>
      )}
      {panel.hidden && <Note>{t(`${LABEL}.panel.hidden`)}</Note>}
      <Journals journals={panel.journals} />
      <AllocationDialog
        mode={mode}
        source={mode ? panel[mode] : null}
        documentType={documentType}
        documentId={documentId}
        onClose={() => setMode(null)}
      />
      {reversing && (
        <ReverseDialog row={reversing} onClose={() => setReversing(null)} />
      )}
    </div>
  );
}

/**
 * Panel alokasi pada halaman detail Payment Entry dan invoice (Finance Fase 4,
 * Requirement 11.3): alokasi, selisih kurs, jurnal, aksi pakai uang muka atau
 * kredit retur, dan pembalikan. Datanya deferred prop `allocationPanel`; server
 * yang menentukan baris dan aksi yang boleh.
 * @param {{documentType: "paymentEntry"|"salesInvoice"|"purchaseInvoice", documentId: string}} props
 * @returns {JSX.Element}
 */
export default function AllocationPanel({ documentType, documentId }) {
  const { t } = useLaravelReactI18n();
  const { allocationPanel: panel, allocationPanelVisible: visible } =
    usePage().props;
  // Server hanya mendaftarkan panel bila berlaku; tanpa itu tidak ada yang
  // dirender (dan tidak ada request deferred).
  if (!visible) return null;

  return (
    <FormPageContent
      value="detail"
      title={t(`${LABEL}.panel.title`)}
      collapsible
      defaultOpen
    >
      <Deferred
        data={["allocationPanel"]}
        fallback={
          <div className="space-y-2 px-1 py-1" aria-hidden="true">
            <Skeleton className="h-4 w-64" />
            <Skeleton className="h-16 w-full" />
          </div>
        }
      >
        <PanelBody
          panel={panel}
          documentType={documentType}
          documentId={documentId}
        />
      </Deferred>
    </FormPageContent>
  );
}
