import { FormPageContent, useFormPage } from "@/Pages/Core/FormPage";
import React, { useMemo, useRef, useState } from "react";
import axios from "axios";

import BranchLinkModel from "@/Pages/Settings/Branches/BranchLinkModel";
import NumberInput from "@/Components/NumberInput";
import CustomerLinkModel from "@/Pages/Sales/Customers/CustomerLinkModel";
import DatetimePicker from "@/Components/DatetimePicker";
import DeliveryNoteLinkModel from "./DeliveryNoteLinkModel";
import { FormCheckbox } from "@/Components/ui/checkbox";
import FormInput from "@/Components/FormInput";
import FormTable from "@/Components/FormTable";
import ItemUnitLinkModel from "@/Pages/Inventory/Items/ItemUnitLinkModel";
import LinkModel from "@/Components/LinkModel";
import PermissionLinkModel from "@/Pages/Core/PermissionLinkModel";
import SalesOrderItemLinkModel from "@/Pages/Sales/SalesOrders/SalesOrderItemLinkModel";
import { Textarea } from "@/Components/ui/textarea";
import WarehouseLinkModel from "@/Pages/Inventory/Warehouses/WarehouseLinkModel";
import { generateRandom } from "@/lib/utils";
import { ACTIVE_VARIANT_FILTER } from "@/lib/activeVariantFilter";
import { gooeyToast as toast } from "@/lib/gooeyToast";
import { EMPTY_DEFAULTS, useDocumentDefaults } from "@/lib/documentDefaults";
import usePermission from "@/Hooks/usePermission";
import { usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

const ASSET_CLASS = "App\\Models\\Asset\\Asset";
const ITEM_VARIANT_CLASS = "App\\Models\\Inventory\\ItemVariant";

export default function Form() {
  const { t } = useLaravelReactI18n();
  const latestOrder = useRef(0);
  // Selama sisa kirim dimuat tabel terkunci: barisnya akan diganti.
  const [loadingRows, setLoadingRows] = useState(false);
  const defaults = usePage().props.defaults ?? EMPTY_DEFAULTS;
  const { branchSettings } = usePage().props;
  // Baris di luar dokumen sumber (sub model ItemVariant/Asset) butuh izin khusus.
  const canOffSource = usePermission(
    "App\\Models\\Inventory\\DeliveryNote",
  ).can("manage_off_source_items");
  const { data, setData, defaultData, dataBefore, isCreate } = useFormPage(
    {
      delivery_date: new Date(),
    },
    {
      trackDefaultValue: false,
    },
  );
  // Cabang Delivery Note mengikuti dokumen asalnya: pesanan sumber, atau dokumen yang diretur. Tanpa keduanya, cabang
  // tersimpan (server menurunkannya dari baris) atau cabang aktif. Gudang sumber harus dari cabang itu.
  const sourceBranchId =
    data.referenceable?.branch?.id ??
    data.referenceable?.branch_id ??
    data.return_against?.branch_id ??
    data.branch_id ??
    branchSettings?.currentBranch?.id;
  const { applyToNewLine, resolveForNewLine, markFieldEdited } =
    useDocumentDefaults(defaults, isCreate ? "delivery_note" : null, {
      items: data.items,
      setData,
      warehouseBranchId: sourceBranchId,
    });
  // Sumber baris dipilih lewat LinkModel multi-model (spec
  // delivery-note-sales-invoice-off-source-items): model utama = baris dokumen
  // sumber (SalesOrderItem/InternalOrderItem), sub model = ItemVariant dan Asset
  // bebas (di luar dokumen sumber). Untuk Sales Order, wrapper
  // SalesOrderItemLinkModel mendukung template link yang menampilkan Asset.
  const itemColumns = useMemo(() => {
    // Baris punya sumber SO/IO, atau ItemVariant/Asset bebas.
    const hasSource = (dataRow) =>
      !!(dataRow?.referenceable || dataRow?.item || dataRow?.asset);
    // Baris Asset: dari baris SO ber-asset_id, atau Asset bebas.
    const isAssetRow = (dataRow) =>
      !!(
        dataRow?.asset ??
        dataRow?.asset_id ??
        dataRow?.referenceable?.asset ??
        dataRow?.referenceable?.asset_id
      );
    const isSalesOrder =
      data.reference_to?.model === "App\\Models\\Sales\\SalesOrder";

    return [
      {
        name: "item",
        titleTrans: "inventory.deliveryNote.columns.item",
        required: true,
        width: 2,
        cell({ dataRow, setData, attributes }) {
          const referenceItemModel = (data.reference_to?.model ?? "") + "Item";
          const SourceItemLinkModel = isSalesOrder
            ? SalesOrderItemLinkModel
            : LinkModel;
          const assetRow = isAssetRow(dataRow);
          const freeRow = !dataRow.referenceable && !dataRow.referenceable_id;
          return (
            <SourceItemLinkModel
              model={referenceItemModel}
              disabledAddButton
              placeholder={t("inventory.deliveryNote.columns.item.placeholder")}
              value={
                freeRow
                  ? (dataRow.asset ?? dataRow.item ?? null)
                  : (dataRow.referenceable ??
                    (dataRow.referenceable_id
                      ? { id: dataRow.referenceable_id }
                      : null))
              }
              disabled={!data.referenceable}
              mainLabel={t("inventory.deliveryNote.columns.item.group_source")}
              subModels={
                !canOffSource
                  ? undefined
                  : [
                      {
                        model: ITEM_VARIANT_CLASS,
                        label: t(
                          "inventory.deliveryNote.columns.item.group_item",
                        ),
                        filters: {
                          ...ACTIVE_VARIANT_FILTER,
                          "item.is_fixed_asset": false,
                        },
                        with: ["defaultUom", "item"],
                        fields: ["is_stock_item"],
                        disabledAddButton: true,
                      },
                      {
                        model: ASSET_CLASS,
                        label: t(
                          "inventory.deliveryNote.columns.item.group_asset",
                        ),
                        group: ["ownership"],
                        filters: { status: { jsonContains: ["active"] } },
                        disabledAddButton: true,
                      },
                    ]
              }
              onValueChange={(val) => {
                // Opsi Asset bebas: dijual, tanpa unit/gudang.
                if (val?.thisModel === ASSET_CLASS) {
                  setData({
                    referenceable: null,
                    referenceable_id: null,
                    referenceable_type: null,
                    item: null,
                    asset: val,
                    asset_id: val.id,
                    unit: null,
                    source_warehouse: null,
                    conversion_factor: 1,
                    quantity: 1,
                    required_quantity: undefined,
                  });
                  return;
                }
                // Opsi ItemVariant bebas.
                if (val?.thisModel === ITEM_VARIANT_CLASS) {
                  const rowPatch = {
                    referenceable: null,
                    referenceable_id: null,
                    referenceable_type: null,
                    item: val,
                    asset: null,
                    asset_id: null,
                    unit: val.default_uom,
                    conversion_factor: val.default_uom?.conversion_factor ?? 1,
                    quantity: 1,
                    required_quantity: undefined,
                  };
                  const defaultLine = applyToNewLine(
                    { ...dataRow, ...rowPatch },
                    val,
                    { warehouseField: "source_warehouse" },
                  );
                  setData({
                    ...rowPatch,
                    source_warehouse: defaultLine.source_warehouse ?? null,
                  });
                  resolveForNewLine(dataRow.id, val, {
                    warehouseField: "source_warehouse",
                  });
                  return;
                }
                // Opsi baris SO/IO.
                setData({
                  referenceable: val,
                  referenceable_id: val?.id,
                  referenceable_type: referenceItemModel,
                  item: val?.item ?? null,
                  asset: val?.asset ?? null,
                  asset_id: val?.asset_id ?? null,
                  unit: val?.asset_id ? null : val?.unit,
                  source_warehouse: val?.asset_id
                    ? null
                    : val?.source_warehouse,
                  conversion_factor: val?.asset_id ? 1 : val?.conversion_factor,
                  quantity: val?.undelivered_quantity,
                  required_quantity: val?.undelivered_quantity,
                  required_conversion_factor: val?.conversion_factor,
                });
              }}
              {...attributes}
              as={assetRow ? "asset:asset_id" : "item:item.item_id"}
              canNavigation={
                assetRow
                  ? "App\\Models\\Asset\\Asset"
                  : "App\\Models\\Inventory\\Item"
              }
              filters={{
                ...(isSalesOrder
                  ? { sales_order_id: data?.referenceable?.id }
                  : { internal_order_id: data?.referenceable?.id }),
                undelivered_quantity: { ">": 0 },
              }}
              with={[
                "item",
                "unit",
                ...(isSalesOrder ? ["asset"] : []),
                "sourceWarehouse",
                "sourceWarehouse.branch",
              ]}
              fields={[
                "undelivered_quantity",
                "conversion_factor",
                ...(isSalesOrder ? ["asset_id"] : []),
                "source_warehouse",
              ]}
            />
          );
        },
      },
      {
        name: "description",
        titleTrans: "inventory.deliveryNote.columns.description",
        show: false,
        type: "text",
        width: 2,
        cell({ dataRow, data, setData, attributes }) {
          return (
            <Textarea
              disabled={!hasSource(dataRow)}
              rows={1}
              value={data ?? ""}
              onChange={(e) => setData("description", e.target.value)}
              {...attributes}
            />
          );
        },
      },
      {
        name: "source_warehouse",
        titleTrans: "inventory.deliveryNote.columns.source_warehouse",
        show: true,
        type: "text",
        width: 2,
        required: true,
        cell({ dataRow, data, setData, attributes }) {
          return (
            <WarehouseLinkModel
              filters={{ branch_id: sourceBranchId }}
              disabled={!hasSource(dataRow) || isAssetRow(dataRow)}
              placeholder={t(
                "inventory.deliveryNote.columns.source_warehouse.placeholder",
              )}
              value={data}
              onValueChange={(val) => {
                markFieldEdited(dataRow.id, "source_warehouse");
                setData("source_warehouse", val);
              }}
              {...attributes}
            />
          );
        },
      },
      {
        name: "quantity",
        titleTrans: "inventory.deliveryNote.columns.quantity",
        required: true,
        type: "number",
        width: 1,
        cell({ dataRow, data, setData, attributes }) {
          return (
            <NumberInput
              {...attributes}
              disabled={!hasSource(dataRow)}
              readOnly={false}
              value={data}
              onValueChange={(value) => {
                setData("quantity", value);
              }}
              // Batas dihitung dalam satuan yang dipilih (sisa pesanan dalam satuan baris sumber).
              max={
                dataRow.required_quantity == null
                  ? undefined
                  : (dataRow.required_quantity *
                      (dataRow.required_conversion_factor || 1)) /
                    (dataRow.conversion_factor || 1)
              }
            />
          );
        },
      },
      {
        name: "unit",
        titleTrans: "inventory.deliveryNote.columns.unit",
        required: true,
        cell({ data, setData, attributes, dataRow }) {
          const itemId =
            dataRow?.referenceable?.item?.item_id ?? dataRow?.item?.item_id;
          return (
            <ItemUnitLinkModel
              disabled={!hasSource(dataRow) || isAssetRow(dataRow)}
              placeholder={t("inventory.deliveryNote.columns.unit.placeholder")}
              value={data}
              onValueChange={(val) =>
                setData({
                  unit: val,
                  conversion_factor: val?.conversion_factor,
                })
              }
              {...attributes}
              filters={{ item_id: itemId }}
            />
          );
        },
      },
    ];
  }, [
    applyToNewLine,
    canOffSource,
    data,
    markFieldEdited,
    resolveForNewLine,
    sourceBranchId,
    t,
  ]);

  return (
    <>
      <FormPageContent
        value="detail"
        title={t("inventory.deliveryNote.detail")}
      >
        <div className="grid gap-x-4 gap-y-4 md:grid-cols-2 [&>div]:grid [&>div]:gap-y-4 [&>div]:grid-cols-1 [&>div]:content-start">
          <div>
            <FormInput
              name="date"
              label={t("inventory.deliveryNote.columns.delivery_date")}
              required
            >
              <DatetimePicker
                type="datetime"
                value={data?.delivery_date}
                onValueChange={(val) => {
                  setData("delivery_date", val);
                }}
              />
            </FormInput>
            {(!data.is_return || data.return_against) && (
              <FormInput
                label={t("inventory.deliveryNote.columns.reference_to")}
                className="col-start-1"
                required
                disabled={data.is_return && !data.reference_to}
                readOnly={data.is_return}
                name="reference_to"
              >
                <PermissionLinkModel
                  filters={{
                    is_submitable: true,
                    model: {
                      in: [
                        "App\\Models\\Sales\\SalesOrder",
                        "App\\Models\\Sales\\InternalOrder",
                      ],
                    },
                  }}
                  fields={["model", "is_submitable"]}
                  value={data.reference_to}
                  onValueChange={(val) => {
                    setData((prev) => ({
                      ...prev,
                      reference_to: val,
                      referenceable: val ? prev.referenceable : null,
                      customer: val ? prev.customer : null,
                      customer_branch: val ? prev.customer_branch : null,
                      items: val ? prev.items : null,
                    }));
                  }}
                />
              </FormInput>
            )}
            {data.reference_to && (
              <FormInput
                label={data.reference_to?.name ?? "-"}
                name="referenceable"
                required
                disabled={!data.reference_to}
                readOnly={data.is_return}
              >
                <LinkModel
                  model={data.reference_to?.model ?? ""}
                  disabledAddButton
                  filters={{
                    date: {
                      "<=": data?.delivery_date ?? new Date().toISOString(),
                    },
                    status: {
                      jsonContains: data?.return_against
                        ? ["delivered", "partially_delivered"]
                        : ["to_deliver", "partially_delivered"],
                    },
                  }}
                  with={[
                    "items",
                    ...(data.reference_to?.model ==
                    "App\\Models\\Sales\\SalesOrder"
                      ? ["customer", "customerBranch"]
                      : []),
                    "branch",
                    "items.item",
                    ...(data.reference_to?.model ===
                    "App\\Models\\Sales\\SalesOrder"
                      ? ["items.asset"]
                      : []),
                    "items.unit",
                    "items.sourceWarehouse",
                    "items.sourceWarehouse.branch",
                  ]}
                  fields={[
                    "branch.id",
                    "items.item",
                    ...(data.reference_to?.model ===
                    "App\\Models\\Sales\\SalesOrder"
                      ? ["is_rent", "items.asset_id"]
                      : []),
                    "items.unit",
                    "items.source_warehouse",
                    "items.quantity",
                    "items.description",
                    "items.undelivered_quantity",
                    "items.conversion_factor",
                  ]}
                  value={data.referenceable}
                  onValueChange={async (val) => {
                    // Respons pilihan lama tidak boleh menimpa pilihan yang lebih baru.
                    const request = ++latestOrder.current;
                    setLoadingRows(!!val?.is_rent);
                    // Baris tanpa sisa tidak dimuat (qty 0 ditolak).
                    const rowsFrom = (redeliverable) =>
                      val?.items
                        ?.map((item) => ({
                          ...item,
                          undelivered_quantity:
                            redeliverable[item.id] ?? item.undelivered_quantity,
                        }))
                        .filter((item) => (item.undelivered_quantity ?? 0) > 0)
                        .map((item) => ({
                          ...item,
                          id: generateRandom(8),
                          referenceable: item,
                          referenceable_type: data.reference_to?.model + "Item",
                          referenceable_id: item.id,
                          source_warehouse: item.asset_id
                            ? null
                            : item.source_warehouse,
                          quantity: item.undelivered_quantity ?? 0,
                          required_quantity: item.undelivered_quantity ?? 0,
                          required_conversion_factor: item.conversion_factor,
                        })) ?? [];
                    setData((prev) => ({
                      ...prev,
                      referenceable: val,
                      referenceable_type: data.reference_to?.model,
                      // Kosong selama dimuat: server menolak simpan, juga dari dialog tambah.
                      referenceable_id: val?.is_rent ? undefined : val?.id,
                      customer: val?.customer,
                      customer_branch: val?.customer_branch ?? val?.branch,
                      items: val?.is_rent ? [] : rowsFrom({}),
                      external_note: val?.external_note,
                    }));
                    if (!val?.is_rent) {
                      return;
                    }

                    // Aset SO sewa: retur sewa juga menaikkan qty terkirim, jadi sisa kirimnya dihitung server.
                    let redeliverable = {};
                    try {
                      redeliverable = (
                        await axios.get(
                          window.route("deliveryNotes.redeliverable", val.id),
                        )
                      ).data;
                    } catch {
                      if (request === latestOrder.current) {
                        toast.error(
                          t("inventory.deliveryNote.redeliverable_failed"),
                        );
                      }
                    }
                    if (request === latestOrder.current) {
                      setLoadingRows(false);
                    }
                    setData((prev) =>
                      request !== latestOrder.current ||
                      prev.referenceable?.id !== val.id ||
                      prev.is_return
                        ? prev
                        : {
                            ...prev,
                            referenceable_id: val.id,
                            items: rowsFrom(redeliverable),
                          },
                    );
                  }}
                />
              </FormInput>
            )}
          </div>
          <div>
            <FormCheckbox
              className="mt-8 mb-3"
              name="is_return"
              label={t("inventory.deliveryNote.columns.is_return")}
              checked={data.is_return || data.return_against}
              valueBefore={
                dataBefore?.is_return != null ||
                dataBefore?.return_against != null
                  ? dataBefore?.is_return || dataBefore?.return_against
                  : undefined
              }
              onCheckedChange={(val) =>
                setData((prev) => ({
                  ...prev,
                  is_return: val,
                  return_against: undefined,
                  referenceable: undefined,
                  reference_to: undefined,
                  customer: undefined,
                  customer_branch: undefined,
                  items: [],
                }))
              }
            />
            {data.is_return && (
              <FormInput
                className="col-start-1"
                label={t("inventory.deliveryNote.columns.return_against")}
                name="return_against"
                required
              >
                <DeliveryNoteLinkModel
                  filters={{
                    delivery_date: {
                      "<=": data?.delivery_date ?? new Date().toISOString(),
                    },
                    status: {
                      jsonContains: ["partially_delivered", "delivered"],
                    },
                  }}
                  appends={["model"]}
                  with={[
                    "referenceable",
                    "referenceTo",
                    "customer",
                    "customerBranch",
                    "items",
                    "items.referenceable",
                    "items.asset",
                    "items.unit",
                    "items.sourceWarehouse",
                  ]}
                  fields={["items.asset_id"]}
                  value={data.return_against}
                  onValueChange={(val) => {
                    const returnRows = val?.items?.map((item) => ({
                      ...item,
                      id: generateRandom(8),
                      return_against_item: item,
                      quantity: item.unreturned_quantity,
                      required_quantity: item.unreturned_quantity,
                      required_conversion_factor: item.conversion_factor,
                    }));
                    setData((prev) => ({
                      ...prev,
                      return_against: val,
                      reference_to: val?.reference_to,
                      referenceable: val?.referenceable,
                      customer: val?.customer,
                      customer_branch: val?.customer_branch,
                      items: returnRows ?? [],
                    }));
                  }}
                />
              </FormInput>
            )}
            {data.referenceable_type === "App\\Models\\Sales\\SalesOrder" && (
              <FormInput
                className="col-start-1"
                label={t("inventory.deliveryNote.columns.customer")}
                required={
                  data.referenceable_type === "App\\Models\\Sales\\SalesOrder"
                }
                name="customer"
                readOnly
                disabled={!data.referenceable}
              >
                <CustomerLinkModel
                  with={["branches"]}
                  fields={["branches.is_main_branch"]}
                  value={data.for_internal ? "" : data.customer}
                  onValueChange={(val) => {
                    if (val?.branches?.length <= 1) {
                      setData("customer_branch", val.branches?.[0]);
                    }
                    setData("customer", val);
                  }}
                />
              </FormInput>
            )}
            {data.referenceable && (
              <FormInput
                label={t(
                  data.referenceable_type === "App\\Models\\Sales\\SalesOrder"
                    ? "inventory.deliveryNote.columns.customer_branch"
                    : "inventory.deliveryNote.columns.internal_branch",
                )}
                required
                name="customer_branch"
                readOnly
              >
                <BranchLinkModel
                  disabled={
                    !data?.referenceable &&
                    data.referenceable_type ===
                      "App\\Models\\Sales\\SalesOrder" &&
                    !data.customer
                  }
                  value={data.customer_branch}
                  onValueChange={(val) => setData("customer_branch", val)}
                  disabledNavigation={true}
                  filters={
                    data.referenceable_type === "App\\Models\\Sales\\SalesOrder"
                      ? {
                          branchable_type: "App\\Models\\Sales\\Customer",
                          branchable_id: data.customer?.id ?? null,
                        }
                      : {
                          branchable_type: null,
                          branchable_id: null,
                        }
                  }
                />
              </FormInput>
            )}
          </div>
        </div>
      </FormPageContent>
      <FormPageContent value="detail" title={t("inventory.deliveryNote.items")}>
        <div className="grid grid-cols-2 gap-x-4 gap-y-4">
          <FormTable
            name="DeliveryNoteItems"
            className="col-start-1 col-span-2"
            columns={itemColumns}
            value={data?.items ?? []}
            readOnly={loadingRows}
            onValueChange={(v) => setData("items", v)}
          />
        </div>
      </FormPageContent>

      <FormPageContent
        value="detail"
        title={t("inventory.deliveryNote.columns.external_note")}
        collapsible
        defaultOpen={defaultData?.external_note}
      >
        <div className="px-1 py-1">
          <FormInput name="external_note">
            <Textarea
              rows={3}
              value={data.external_note ?? ""}
              onChange={(e) => setData("external_note", e.target.value)}
            />
          </FormInput>
        </div>
      </FormPageContent>
    </>
  );
}
