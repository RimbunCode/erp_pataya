import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu";

import { Button } from "@/Components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/Components/ui/dialog";
import Form from "./Form";
import { FormPage } from "@/Pages/Core/FormPage";
import RelationPanels from "@/Pages/Core/Components/RelationPanels";
import Link from "@/Components/Link";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { router, usePage } from "@inertiajs/react";
import { formatNumber } from "@/Components/NumberInput/formatNumber";
import { useState } from "react";
import { inArray, isValidStatus } from "@/lib/utils";

function QtyBadge({ delta }) {
  const { t } = useLaravelReactI18n();
  if (delta === null || delta === undefined) return null;
  if (delta > 0)
    return (
      <span className="ml-1 text-xs font-medium text-success-text">
        {t("core.reconcile.over", { count: `+${delta}` })}
      </span>
    );
  if (delta < 0)
    return (
      <span className="ml-1 text-xs font-medium text-red-600">
        {t("core.reconcile.under", { count: delta })}
      </span>
    );
  return (
    <span className="ml-1 text-xs font-medium text-gray-500">
      {t("core.reconcile.match")}
    </span>
  );
}

function ItemsQtyTable({ items, invoicePrices }) {
  const { t } = useLaravelReactI18n();
  const numberFormat = usePage().props.preferences?.default_number_format;
  if (!items?.length) return null;

  return (
    <div className="mt-4 overflow-x-auto rounded border">
      <table className="w-full text-sm">
        <thead className="bg-muted text-muted-foreground">
          <tr>
            <th className="px-3 py-2 text-left">{t("core.reconcile.item")}</th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.qty_po")}
            </th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.received")}
            </th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.delta_receive")}
            </th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.billed")}
            </th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.delta_bill")}
            </th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.invoice_price")}
            </th>
          </tr>
        </thead>
        <tbody>
          {items.map((item) => {
            const deltaReceive = (item.received_quantity ?? 0) - item.quantity;
            const deltaBill = (item.billed_quantity ?? 0) - item.quantity;
            return (
              <tr key={item.id} className="border-t">
                <td className="px-3 py-2">
                  {item.item_name ?? item.item?.name ?? item.item?.code}
                </td>
                <td className="px-3 py-2 text-right">{item.quantity}</td>
                <td className="px-3 py-2 text-right">
                  {item.received_quantity ?? 0}
                </td>
                <td className="px-3 py-2 text-right">
                  <QtyBadge delta={deltaReceive} />
                </td>
                <td className="px-3 py-2 text-right">
                  {item.billed_quantity ?? 0}
                </td>
                <td className="px-3 py-2 text-right">
                  <QtyBadge delta={deltaBill} />
                </td>
                <td className="px-3 py-2 text-right text-warning-text">
                  {invoicePrices?.[item.id]
                    ?.map((price) => formatNumber(price, { numberFormat }))
                    .join(", ") ?? "-"}
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

export default function Show({ purchaseOrder, defaultData, invoicePrices }) {
  const { t } = useLaravelReactI18n();
  const route = window.route;

  const [syncDialogOpen, setSyncDialogOpen] = useState(false);
  const [markDoneDialogOpen, setMarkDoneDialogOpen] = useState(false);
  const [reopenDialogOpen, setReopenDialogOpen] = useState(false);
  const [loading, setLoading] = useState(false);
  const [mismatchErrors, setMismatchErrors] = useState([]);

  const hasMismatch = purchaseOrder?.items?.some((item) => {
    const deltaReceive = (item.received_quantity ?? 0) - item.quantity;
    const deltaBill = (item.billed_quantity ?? 0) - item.quantity;
    return deltaReceive !== 0 || deltaBill !== 0;
  });

  const handleSyncItems = () => {
    setLoading(true);
    router.post(
      route("purchaseOrders.syncItems", purchaseOrder.id),
      {},
      {
        onFinish: () => {
          setLoading(false);
          setSyncDialogOpen(false);
        },
      },
    );
  };

  const handleReopen = () => {
    setLoading(true);
    router.post(
      route("purchaseOrders.reopen", purchaseOrder.id),
      {},
      {
        onSuccess: () => setReopenDialogOpen(false),
        onFinish: () => setLoading(false),
      },
    );
  };

  const handleMarkDone = () => {
    setLoading(true);
    setMismatchErrors([]);
    router.post(
      route("purchaseOrders.markDone", purchaseOrder.id),
      {},
      {
        onError: (errors) => {
          if (errors.mismatches) {
            setMismatchErrors(
              Array.isArray(errors.mismatches)
                ? errors.mismatches
                : JSON.parse(errors.mismatches),
            );
          }
          setLoading(false);
        },
        onSuccess: () => {
          setLoading(false);
          setMarkDoneDialogOpen(false);
        },
      },
    );
  };

  return (
    <>
      <FormPage
        isCreate={!purchaseOrder}
        ignoreDraft={defaultData}
        name="purchaseOrder"
        disabled={purchaseOrder?.submitted_at}
        submitable
        defaultValues={defaultData}
        controls={() => {
          if (purchaseOrder?.submitted_at) {
            return (
              <>
                {/* Tombol Sync Items & Mark Done */}
                {isValidStatus(purchaseOrder?.status) && hasMismatch && (
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => setSyncDialogOpen(true)}
                  >
                    {t("core.reconcile.sync_items")}
                  </Button>
                )}
                {inArray(purchaseOrder?.status, "completed") ? (
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => setReopenDialogOpen(true)}
                  >
                    {t("core.reconcile.reopen")}
                  </Button>
                ) : (
                  isValidStatus(purchaseOrder?.status) && (
                    <Button
                      type="button"
                      variant="default"
                      size="sm"
                      onClick={() => setMarkDoneDialogOpen(true)}
                    >
                      {t("core.reconcile.mark_done")}
                    </Button>
                  )
                )}

                {isValidStatus(purchaseOrder?.status) &&
                  !inArray(purchaseOrder?.status, "completed") && (
                    <DropdownMenu>
                      <DropdownMenuTrigger asChild>
                        <Button
                          type="button"
                          className="p-2! size-fit h-8"
                          variant="secondary"
                        >
                          {t("core.form.actions")}
                        </Button>
                      </DropdownMenuTrigger>
                      <DropdownMenuContent>
                        <DropdownMenuItem asChild>
                          <Link
                            href={route("purchaseReceipts.create", {
                              ref: `purchaseOrder/${purchaseOrder?.id}`,
                            })}
                          >
                            {t(
                              "purchase.purchaseOrder.actions.create_purchase_receipt",
                            )}
                          </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                          <Link
                            href={route("purchaseInvoices.create", {
                              ref: `purchaseOrder/${purchaseOrder?.id}`,
                            })}
                          >
                            {t(
                              "purchase.purchaseOrder.actions.create_purchase_invoice",
                            )}
                          </Link>
                        </DropdownMenuItem>
                      </DropdownMenuContent>
                    </DropdownMenu>
                  )}
              </>
            );
          }
        }}
      >
        <Form />

        {/* Tabel tracking qty per item */}
        {purchaseOrder?.submitted_at && (
          <ItemsQtyTable
            invoicePrices={invoicePrices}
            items={purchaseOrder.items}
          />
        )}

        {purchaseOrder?.submitted_at && <RelationPanels />}
      </FormPage>

      {/* Dialog konfirmasi Sync Items */}
      <Dialog open={syncDialogOpen} onOpenChange={setSyncDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t("core.reconcile.sync_items")}</DialogTitle>
            <DialogDescription>
              {t("core.reconcile.sync_po_description")}
            </DialogDescription>
          </DialogHeader>

          <ItemsQtyTable
            invoicePrices={invoicePrices}
            items={purchaseOrder?.items}
          />

          <DialogFooter>
            <Button
              variant="outline"
              onClick={() => setSyncDialogOpen(false)}
              disabled={loading}
            >
              {t("core.reconcile.cancel")}
            </Button>
            <Button onClick={handleSyncItems} disabled={loading}>
              {loading
                ? t("core.reconcile.processing")
                : t("core.reconcile.sync_items")}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Dialog konfirmasi Mark Done */}
      <Dialog open={reopenDialogOpen} onOpenChange={setReopenDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t("core.reconcile.reopen")}</DialogTitle>
            <DialogDescription>
              {t("core.reconcile.reopen_description")}
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button
              variant="outline"
              onClick={() => setReopenDialogOpen(false)}
              disabled={loading}
            >
              {t("core.reconcile.cancel")}
            </Button>
            <Button onClick={handleReopen} disabled={loading}>
              {loading
                ? t("core.reconcile.processing")
                : t("core.reconcile.reopen")}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={markDoneDialogOpen} onOpenChange={setMarkDoneDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t("core.reconcile.mark_done")}</DialogTitle>
            <DialogDescription>
              {t("core.reconcile.done_po_description")}
            </DialogDescription>
          </DialogHeader>

          {mismatchErrors.length > 0 && (
            <div className="rounded border border-red-300 bg-red-50 p-3">
              <p className="mb-2 text-sm font-medium text-red-700">
                {t("core.reconcile.mismatch")}
              </p>
              <ul className="space-y-1 text-sm text-red-600">
                {mismatchErrors.map((m, i) => (
                  <li key={i}>
                    <strong>{m.item_name}</strong>:{" "}
                    {t("core.reconcile.received")} {m.received_qty} ≠{" "}
                    {t("core.reconcile.billed")} {m.billed_qty}
                  </li>
                ))}
              </ul>
            </div>
          )}

          <DialogFooter>
            <Button
              variant="outline"
              onClick={() => setMarkDoneDialogOpen(false)}
              disabled={loading}
            >
              {t("core.reconcile.cancel")}
            </Button>
            <Button onClick={handleMarkDone} disabled={loading}>
              {loading
                ? t("core.reconcile.processing")
                : t("core.reconcile.mark_done")}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
