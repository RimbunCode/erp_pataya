import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu";
import { calculateArray, inArray, isValidStatus } from "@/lib/utils";

import { Button } from "@/Components/ui/button";
import { ChevronsUpDown } from "lucide-react";
import Form from "./Form";
import { FormPage } from "@/Pages/Core/FormPage";
import RelationPanels from "@/Pages/Core/Components/RelationPanels";
import Link from "@/Components/Link";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { usePage } from "@inertiajs/react";
import { useState } from "react";
import PriceControlWarnings from "@/Pages/Finances/Components/PriceControlWarnings";
import PostedAccountsPanel from "@/Pages/Finances/Components/PostedAccountsPanel";
import AllocationPanel from "@/Pages/Finances/Components/Settlement/AllocationPanel";
import TaxBreakdownPanel from "@/Pages/Finances/Components/TaxBreakdownPanel";
import TaxInvoicePanel from "@/Pages/Finances/Components/TaxInvoice/TaxInvoicePanel";
import TaxInvoiceDialog from "@/Pages/Finances/Components/TaxInvoice/TaxInvoiceDialog";
import TaxInvoiceCancelDialog from "@/Pages/Finances/Components/TaxInvoice/TaxInvoiceCancelDialog";

export default function Show({ salesInvoice, defaultData }) {
  const route = window.route;
  const { t } = useLaravelReactI18n();
  const { flash, taxInvoice } = usePage().props;
  // Aksi Faktur Pajak (spek finance-tax-invoice-issue): hanya petunjuk tampilan, server memeriksa ulang izin dan syarat.
  const [taxDialog, setTaxDialog] = useState(null);
  const hasTaxActions =
    !!salesInvoice?.submitted_at &&
    !!(
      taxInvoice?.can_record ||
      taxInvoice?.can_cancel ||
      taxInvoice?.can_replace
    );
  const showBaseActions =
    !!salesInvoice?.submitted_at && isValidStatus(salesInvoice?.status);
  // `items` berisi baris SO, ItemVariant bebas, dan Asset -- kelayakan nota kredit
  // (unreturned_quantity) menghitung semuanya.
  const allItems = salesInvoice?.items ?? [];

  return (
    <FormPage
      defaultValues={defaultData}
      isCreate={!salesInvoice}
      ignoreDraft={defaultData}
      name="salesInvoice"
      disabled={salesInvoice?.submitted_at}
      submitable
      controls={() => {
        if (
          hasTaxActions ||
          (showBaseActions &&
            ((!salesInvoice?.is_return &&
              calculateArray(allItems, "unreturned_quantity", "+") > 0) ||
              inArray(salesInvoice?.status, [
                "unpaid",
                "partially_paid",
                "returned",
              ])))
        ) {
          return (
            <>
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button
                    type="button"
                    className="p-2! size-fit h-8"
                    variant="secondary"
                  >
                    {t("core.form.actions")}
                    <ChevronsUpDown />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent>
                  {showBaseActions &&
                    inArray(salesInvoice?.status, [
                      "unpaid",
                      "partially_paid",
                      "returned",
                    ]) && (
                      <DropdownMenuItem asChild>
                        <Link
                          href={route("paymentEntries.create", {
                            ref: `salesInvoice/${salesInvoice?.id}`,
                          })}
                        >
                          {t(
                            "finances.salesInvoice.actions.create_payment_entry",
                          )}
                        </Link>
                      </DropdownMenuItem>
                    )}
                  {showBaseActions &&
                    !salesInvoice?.is_return &&
                    calculateArray(allItems, "unreturned_quantity", "+") >
                      0 && (
                      <DropdownMenuItem asChild>
                        <Link
                          href={route("salesInvoices.create", {
                            ref: `salesInvoice/${salesInvoice?.id}`,
                          })}
                        >
                          {t(
                            "finances.salesInvoice.actions.create_credit_note",
                          )}
                        </Link>
                      </DropdownMenuItem>
                    )}
                  {taxInvoice?.can_record && (
                    <DropdownMenuItem onSelect={() => setTaxDialog("record")}>
                      {t("finances.taxInvoice.actions.record")}
                    </DropdownMenuItem>
                  )}
                  {taxInvoice?.can_replace && (
                    <DropdownMenuItem onSelect={() => setTaxDialog("replace")}>
                      {t("finances.taxInvoice.actions.replace")}
                    </DropdownMenuItem>
                  )}
                  {taxInvoice?.can_cancel && (
                    <DropdownMenuItem onSelect={() => setTaxDialog("cancel")}>
                      {t("finances.taxInvoice.actions.cancel")}
                    </DropdownMenuItem>
                  )}
                </DropdownMenuContent>
              </DropdownMenu>
            </>
          );
        }
      }}
      cancelNote={
        taxInvoice?.active ? (
          <p
            role="note"
            data-testid="tax-invoice-cancel-note"
            className="text-sm text-amber-800 dark:text-amber-200"
          >
            {t("finances.taxInvoice.cancel_invoice_note", {
              serial: taxInvoice.active.serial_number,
            })}
          </p>
        ) : null
      }
      banner={
        <PriceControlWarnings
          title={t("finances.salesInvoice.price_warning_title")}
          warnings={flash?.priceWarnings ?? []}
        />
      }
    >
      <Form />
      <PostedAccountsPanel isNew={!salesInvoice} />
      {salesInvoice?.submitted_at && (
        <AllocationPanel
          documentType="salesInvoice"
          documentId={salesInvoice.id}
        />
      )}
      <TaxBreakdownPanel isNew={!salesInvoice} />
      <TaxInvoicePanel isNew={!salesInvoice} />
      {salesInvoice?.id && taxInvoice && (
        <>
          <TaxInvoiceDialog
            open={taxDialog === "record" || taxDialog === "replace"}
            mode={taxDialog === "replace" ? "replace" : "record"}
            url={route(
              taxDialog === "replace"
                ? "salesInvoices.taxInvoice.replace"
                : "salesInvoices.taxInvoice.record",
              salesInvoice.id,
            )}
            data={taxInvoice}
            onClose={() => setTaxDialog(null)}
          />
          <TaxInvoiceCancelDialog
            open={taxDialog === "cancel"}
            url={route("salesInvoices.taxInvoice.cancel", salesInvoice.id)}
            data={taxInvoice}
            onClose={() => setTaxDialog(null)}
          />
        </>
      )}
      {salesInvoice?.submitted_at && <RelationPanels />}
    </FormPage>
  );
}
