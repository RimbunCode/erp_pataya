import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/Components/ui/dropdown-menu";
import { inArray, isValidStatus } from "@/lib/utils";

import { Button } from "@/Components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/Components/ui/dialog";
import { ChevronsUpDown } from "lucide-react";
import Form from "./Form";
import { FormPage } from "@/Pages/Core/FormPage";
import RelationPanels from "@/Pages/Core/Components/RelationPanels";
import Link from "@/Components/Link";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { router, usePage } from "@inertiajs/react";
import { formatNumber } from "@/Components/NumberInput/formatNumber";
import { useState } from "react";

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

function RentalStatusBadge({ status }) {
  const { t } = useLaravelReactI18n();
  const map = {
    running: { label: t("core.reconcile.running"), className: "text-blue-600" },
    completed: {
      label: t("core.reconcile.completed"),
      className: "text-success-text",
    },
    partially_completed: {
      label: t("core.reconcile.partially_completed"),
      className: "text-warning-text",
    },
  };
  const entry = map[status];
  if (!entry) return null;

  return (
    <span className={`text-xs font-medium ${entry.className}`}>
      {entry.label}
    </span>
  );
}

function RentalDurationTable({ items, durations }) {
  const { t } = useLaravelReactI18n();
  if (!items?.length) return null;

  return (
    <div className="mt-4 overflow-x-auto rounded border">
      <table className="w-full text-sm">
        <thead className="bg-muted text-muted-foreground">
          <tr>
            <th className="px-3 py-2 text-left">{t("core.reconcile.item")}</th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.duration_days")}
            </th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.status")}
            </th>
          </tr>
        </thead>
        <tbody>
          {items.map((item) => {
            const duration = durations?.[item.id];
            if (!duration || !duration.status) return null;
            const totalDays = duration.segments.reduce(
              (sum, s) => sum + s.duration_days,
              0,
            );
            return (
              <tr key={item.id} className="border-t">
                <td className="px-3 py-2">
                  {item.item_name ?? item.item?.name}
                </td>
                <td className="px-3 py-2 text-right">{totalDays}</td>
                <td className="px-3 py-2 text-right">
                  <RentalStatusBadge status={duration.status} />
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

// Jasa tidak pernah masuk Delivery Note, jadi selisih kirimnya bukan selisih.
const isServiceRow = (item) =>
  !item.asset_id && item.item?.is_stock_item === false;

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
              {t("core.reconcile.qty_so")}
            </th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.delivered")}
            </th>
            <th className="px-3 py-2 text-right">
              {t("core.reconcile.delta_deliver")}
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
            const deltaDeliver = isServiceRow(item)
              ? 0
              : (item.delivered_quantity ?? 0) - item.quantity;
            const deltaBill = (item.billed_quantity ?? 0) - item.quantity;
            return (
              <tr key={item.id} className="border-t">
                <td className="px-3 py-2">
                  {item.item_name ?? item.item?.name}
                </td>
                <td className="px-3 py-2 text-right">{item.quantity}</td>
                <td className="px-3 py-2 text-right">
                  {item.delivered_quantity ?? 0}
                </td>
                <td className="px-3 py-2 text-right">
                  <QtyBadge delta={deltaDeliver} />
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

export default function Show({
  salesOrder,
  invoicePrices,
  defaultData,
  flash,
  hasUnbilledRentalPeriod = false,
}) {
  const { t } = useLaravelReactI18n();
  const route = window.route;

  const [syncDialogOpen, setSyncDialogOpen] = useState(false);
  const [markDoneDialogOpen, setMarkDoneDialogOpen] = useState(false);
  const [reopenDialogOpen, setReopenDialogOpen] = useState(false);
  const [loading, setLoading] = useState(false);
  const [mismatchErrors, setMismatchErrors] = useState([]);

  // `items` berisi baris ItemVariant dan baris Asset sekaligus.
  const allItems = salesOrder?.items ?? [];

  const hasMismatch = allItems.some((item) => {
    const deltaDeliver = isServiceRow(item)
      ? 0
      : (item.delivered_quantity ?? 0) - item.quantity;
    const deltaBill = (item.billed_quantity ?? 0) - item.quantity;
    return deltaDeliver !== 0 || deltaBill !== 0;
  });

  const handleSyncItems = () => {
    setLoading(true);
    router.post(
      route("salesOrders.syncItems", salesOrder.id),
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
      route("salesOrders.reopen", salesOrder.id),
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
      route("salesOrders.markDone", salesOrder.id),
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
        isCreate={!salesOrder}
        ignoreDraft={defaultData}
        name="salesOrder"
        disabled={salesOrder?.submitted_at}
        submitable
        defaultValues={defaultData}
        banner={
          flash?.errorItems && (
            <div className="flex flex-col gap-x-2 text-sm alert error p-4">
              <h3 className="text-base font-semibold">
                {t("core.form.errors.title")}
              </h3>
              <ul className="block pl-5">
                {flash.errorItems.map((value, index) => (
                  <li key={index} className="list-disc">
                    {t(value)}
                  </li>
                ))}
              </ul>
            </div>
          )
        }
        controls={() => {
          if (salesOrder?.submitted_at) {
            return (
              <>
                {/* Tombol Sync Items & Mark Done */}
                {isValidStatus(salesOrder?.status) && hasMismatch && (
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => setSyncDialogOpen(true)}
                  >
                    {t("core.reconcile.sync_items")}
                  </Button>
                )}
                {inArray(salesOrder?.status, "completed") ? (
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => setReopenDialogOpen(true)}
                  >
                    {t("core.reconcile.reopen")}
                  </Button>
                ) : (
                  isValidStatus(salesOrder?.status) && (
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

                {((isValidStatus(salesOrder?.status) &&
                  inArray(salesOrder?.status, [
                    "to_bill",
                    "to_deliver",
                    "partially_paid",
                    "partially_delivered",
                    "partially_billed",
                    "over_delivered",
                    "over_billed",
                  ])) ||
                  // Sewa: periode berikutnya tetap bisa ditagih walau SO sudah "billed"; SO "completed" (ditutup manual) tidak.
                  (hasUnbilledRentalPeriod &&
                    !inArray(salesOrder?.status, [
                      "draft",
                      "submitted",
                      "canceled",
                      "rejected",
                      "deleted",
                      "closed",
                      "completed",
                    ]))) && (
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
                      {((hasUnbilledRentalPeriod &&
                        !inArray(salesOrder?.status, "completed")) ||
                        inArray(salesOrder?.status, [
                          "to_bill",
                          "partially_billed",
                          "partially_paid",
                          "over_billed",
                        ])) && (
                        <DropdownMenuItem asChild>
                          <Link
                            href={route("salesInvoices.create", {
                              ref: `salesOrder/${salesOrder?.id}`,
                            })}
                          >
                            {t("sales.salesOrder.actions.create_sales_invoice")}
                          </Link>
                        </DropdownMenuItem>
                      )}
                      {inArray(salesOrder?.status, [
                        "to_deliver",
                        "partially_delivered",
                        "over_delivered",
                      ]) && (
                        <DropdownMenuItem asChild>
                          <Link
                            href={route("deliveryNotes.create", {
                              ref: `salesOrder/${salesOrder?.id}`,
                            })}
                          >
                            {t("sales.salesOrder.actions.create_delivery_note")}
                          </Link>
                        </DropdownMenuItem>
                      )}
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
        {salesOrder?.submitted_at && (
          <ItemsQtyTable invoicePrices={invoicePrices} items={allItems} />
        )}

        {/* Tabel durasi & status sewa rental */}
        {salesOrder?.is_rent && salesOrder?.submitted_at && (
          <RentalDurationTable
            items={allItems}
            durations={salesOrder.rental_durations}
          />
        )}
        {salesOrder?.submitted_at && <RelationPanels />}
      </FormPage>

      {/* Dialog konfirmasi Sync Items */}
      <Dialog open={syncDialogOpen} onOpenChange={setSyncDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t("core.reconcile.sync_items")}</DialogTitle>
            <DialogDescription>
              {t("core.reconcile.sync_so_description")}
            </DialogDescription>
          </DialogHeader>

          <ItemsQtyTable invoicePrices={invoicePrices} items={allItems} />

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
              {t("core.reconcile.done_so_description")}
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
                    {t("core.reconcile.delivered")} {m.delivered_qty} ≠{" "}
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
