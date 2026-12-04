import { useLaravelReactI18n } from "laravel-react-i18n";

import { Skeleton } from "@/Components/ui/skeleton";

import AllocationLines from "./AllocationLines";
import useAmountFormat from "./useAmountFormat";

const LABEL = "finances.paymentAllocation.ui";

function Note({ children, role = "status" }) {
  return (
    <p role={role} className="px-1 py-1 text-sm text-muted-foreground">
      {children}
    </p>
  );
}

/**
 * Hasil `useOpenDocuments` beserta total per pihak dalam mata uang dasar
 * (UI-2) dan isian alokasinya.
 * @param {object} props
 * @param {{data: object|null, loading: boolean, failed: boolean}} props.request
 * @param {Array<object>} props.lines baris yang diisi; prop lain diteruskan ke
 *   `AllocationLines`
 * @returns {JSX.Element}
 */
export default function OpenDocumentsSection({ request, lines, ...props }) {
  const { t } = useLaravelReactI18n();
  const amount = useAmountFormat();
  const { data, failed } = request;

  if (failed) return <Note role="alert">{t(`${LABEL}.load_failed`)}</Note>;
  if (!data) {
    return (
      <div className="space-y-2" aria-hidden="true">
        <Skeleton className="h-4 w-64" />
        <Skeleton className="h-16 w-full" />
      </div>
    );
  }
  const empty = data.documents.length === 0 && (lines ?? []).length === 0;

  return (
    <div className="space-y-2">
      <dl className="grid grid-cols-[max-content_1fr] gap-x-4 text-sm">
        <dt>{t(`${LABEL}.total_outstanding`)}</dt>
        <dd>{amount(data.total_outstanding_base, data.base_currency)}</dd>
        {data.balance_base !== null && (
          <>
            <dt>{t(`${LABEL}.party_balance`)}</dt>
            <dd>{amount(data.balance_base, data.base_currency)}</dd>
          </>
        )}
      </dl>
      {data.truncated && <Note>{t(`${LABEL}.truncated`)}</Note>}
      {empty ? (
        <Note>{t(`${LABEL}.no_open_documents`)}</Note>
      ) : (
        <AllocationLines
          documents={data.documents}
          lines={lines}
          baseCurrency={data.base_currency}
          {...props}
        />
      )}
    </div>
  );
}
