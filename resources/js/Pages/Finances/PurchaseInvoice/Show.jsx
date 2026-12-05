import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu";
import { calculateArray, inArray, isValidStatus } from "@/lib/utils";

import AssetCompletionAlert from "@/Pages/Asset/Assets/AssetCompletionAlert";
import { Button } from "@/Components/ui/button";
import { ChevronsUpDownIcon } from "lucide-react";
import Form from "./Form";
import { FormPage } from "@/Pages/Core/FormPage";
import RelationPanels from "@/Pages/Core/Components/RelationPanels";
import Link from "@/Components/Link";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { usePage } from "@inertiajs/react";
import PriceControlWarnings from "@/Pages/Finances/Components/PriceControlWarnings";
import PostedAccountsPanel from "@/Pages/Finances/Components/PostedAccountsPanel";
import AllocationPanel from "@/Pages/Finances/Components/Settlement/AllocationPanel";
import TaxBreakdownPanel from "@/Pages/Finances/Components/TaxBreakdownPanel";

export default function Show({ purchaseInvoice, defaultData, fixedAssets }) {
  const { t } = useLaravelReactI18n();
  const { flash } = usePage().props;
  return (
    <FormPage
      defaultValues={defaultData}
      isCreate={!purchaseInvoice}
      ignoreDraft={defaultData}
      name="purchaseInvoice"
      disabled={(purchaseInvoice?.status ?? "draft") != "draft"}
      submitable
      controls={() => {
        if (
          purchaseInvoice?.submitted_at &&
          isValidStatus(purchaseInvoice?.status) &&
          ((!purchaseInvoice?.is_return &&
            calculateArray(purchaseInvoice?.items, "unreturned_quantity", "+") >
              0) ||
            inArray(purchaseInvoice?.status, [
              "unpaid",
              "partially_paid",
              "returned",
            ]))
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
                    <ChevronsUpDownIcon />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent>
                  {inArray(purchaseInvoice?.status, [
                    "unpaid",
                    "partially_paid",
                    "returned",
                  ]) && (
                    <DropdownMenuItem asChild>
                      <Link
                        href={route("paymentEntries.create", {
                          ref: `purchaseInvoice/${purchaseInvoice?.id}`,
                        })}
                      >
                        {t(
                          "finances.purchaseInvoice.actions.create_payment_entry",
                        )}
                      </Link>
                    </DropdownMenuItem>
                  )}
                  {!purchaseInvoice?.is_return &&
                    calculateArray(
                      purchaseInvoice?.items,
                      "unreturned_quantity",
                      "+",
                    ) > 0 && (
                      <DropdownMenuItem asChild>
                        <Link
                          href={route("purchaseInvoices.create", {
                            ref: `purchaseInvoice/${purchaseInvoice?.id}`,
                          })}
                        >
                          {t(
                            "finances.purchaseInvoice.actions.create_debit_note",
                          )}
                        </Link>
                      </DropdownMenuItem>
                    )}
                </DropdownMenuContent>
              </DropdownMenu>
            </>
          );
        }
      }}
      banner={
        <>
          <PriceControlWarnings
            title={t("finances.purchaseInvoice.price_warning_title")}
            warnings={flash?.priceWarnings ?? []}
          />
          <AssetCompletionAlert
            assets={fixedAssets}
            sourceDocumentType="purchase_invoice"
            sourceDocumentId={purchaseInvoice?.id}
          />
        </>
      }
    >
      <Form />
      <PostedAccountsPanel isNew={!purchaseInvoice} />
      {purchaseInvoice?.submitted_at && (
        <AllocationPanel
          documentType="purchaseInvoice"
          documentId={purchaseInvoice.id}
        />
      )}
      <TaxBreakdownPanel isNew={!purchaseInvoice} />
      {purchaseInvoice?.submitted_at && <RelationPanels />}
    </FormPage>
  );
}
