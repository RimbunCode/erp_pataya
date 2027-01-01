import { FormPageContent, useFormPage } from "@/Pages/Core/FormPage";
import { gooeyToast } from "@/lib/gooeyToast";
import { useShiftTermDates } from "@/lib/shiftTermDates";
import React, { useCallback, useEffect, useRef } from "react";
import SelectModel, { loadFromModel } from "@/Components/SelectModel";
import { generateRandom } from "@/lib/utils";
import {
  EMPTY_TAX_RULE_VERSIONS,
  effectiveTaxFilter,
  rulesOf,
  taxesOfRow,
} from "@/lib/taxRules";
import {
  previewInvoiceLine,
  summarizeTaxLines,
  discountKeyOf,
} from "@/lib/invoiceTaxPreview";
import { calculatePurchaseOrderAmounts } from "./purchaseOrderAmounts";
import {
  EMPTY_DEFAULTS,
  taxPatch,
  taxRowError,
  useDocumentDefaults,
} from "@/lib/documentDefaults";

import AdditionalDiscount from "@/Pages/Finances/Components/AdditionalDiscount";
import NumberInput from "@/Components/NumberInput";
import { formatNumber } from "@/Components/NumberInput/formatNumber";
import { numberSeparators } from "@/Components/NumberInput/parseNumberFormat";
import CurrencyLinkModel from "@/Pages/Core/CurrencyLinkModel";
import DatetimePicker from "@/Components/DatetimePicker";
import FormInput from "@/Components/FormInput";
import FormTable from "@/Components/FormTable";
import ItemBarcode from "@/Pages/Inventory/Items/ItemBarcode";
import ItemForm from "./ItemForm";
import ItemUnitLinkModel from "@/Pages/Inventory/Items/ItemUnitLinkModel";
import ItemVariantLinkModel from "@/Pages/Inventory/Items/ItemVariantLinkModel";
import PaymentSchedule from "@/Pages/Finances/Components/PaymentSchedule";
import SupplierLinkModel from "../Suppliers/SupplierLinkModel";
import TaxLinkModel from "@/Pages/Finances/Taxes/TaxLinkModel";
import { Textarea } from "@/Components/ui/textarea";
import WarehouseLinkModel from "@/Pages/Inventory/Warehouses/WarehouseLinkModel";
import InputError from "@/Components/InputError";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { useMemo } from "react";
import { usePage } from "@inertiajs/react";

// Status yang tidak boleh jadi sumber impor, sama dengan SourceDocumentGuard di server.
const UNUSABLE_SOURCE_STATUSES = [
  "draft",
  "need_approval",
  "rejected",
  "canceled",
  "closed",
  "inactive",
  "deleted",
];

export function PurchaseOrderFields({
  data,
  setData,
  defaultData,
  disabled,
  dataBefore,
  isCreate,
  errors,
  sourceLocked = false,
  sourceItemActions,
  renderSourceWarning,
}) {
  const { t } = useLaravelReactI18n();
  const changeDate = useShiftTermDates(setData, data?.date);
  const pageProps = usePage().props;
  const loadFrom = pageProps.loadFrom;
  const defaults = pageProps.defaults ?? EMPTY_DEFAULTS;
  const { default_currency_id, default_number_format } = pageProps.preferences;
  const {
    applyToNewLine,
    applyPaymentTerm,
    resolveForNewLine: resolveLineDefaults,
    markFieldEdited,
    isFieldEdited,
  } = useDocumentDefaults(defaults, isCreate ? "purchase_order" : null, {
    items: data.items,
    setData,
    multiTax: true,
  });
  // Pajak majemuk per item: versi aturan di-resolve PER pajak (faktor DPP, pajak potong), sama dengan invoice.
  const taxRuleVersions = pageProps.taxRuleVersions ?? EMPTY_TAX_RULE_VERSIONS;
  const entriesOf = useCallback(
    (row) => rulesOf(row, taxRuleVersions, data?.date),
    [taxRuleVersions, data?.date],
  );
  const paymentDefaultsApplied = useRef(false);
  const headerWarehouseEdited = useRef(false);

  const resolveForNewLine = useCallback(
    (rowId, item, warehouseField) => {
      if (headerWarehouseEdited.current && warehouseField) {
        markFieldEdited(rowId, warehouseField);
      }
      return resolveLineDefaults(rowId, item, { warehouseField });
    },
    [markFieldEdited, resolveLineDefaults],
  );

  useEffect(() => {
    if (paymentDefaultsApplied.current) return;
    if (data.payment_schedules?.length) {
      paymentDefaultsApplied.current = true;
      return;
    }
    if (defaults.payment_term_template?.items?.length) {
      setData(
        "payment_schedules",
        applyPaymentTerm(data.payment_schedules, data.date ?? new Date()),
      );
      paymentDefaultsApplied.current = true;
    }
  }, [
    applyPaymentTerm,
    data.date,
    data.payment_schedules,
    defaults.payment_term_template,
    setData,
  ]);

  // Dihitung langsung dari quantity*rate mentah + alokasi diskon saat ini --
  // BUKAN dari calculateArray(data.items, "basic_amount", "+"). Alasan: field
  // basic_amount/tax_amount di data.items hanya di-refresh oleh mapItem milik
  // FormTable, dan mapItem itu cuma jalan ulang saat referensi array `items`
  // berubah (lihat FormTable.jsx useEffect di applyMapItem) -- bukan saat
  // discount_on/discount_rate/discount_amount berubah sendirian. Kalau header
  // ikut bergantung ke data.items.basic_amount, Total jadi tidak reaktif saat
  // user mengetik diskon tanpa menyentuh baris item. Menghitung ulang di sini
  // membuat header selalu reaktif terlepas dari kapan mapItem terakhir jalan.
  // Basis MENTAH (sebelum diskon) -- dipakai AdditionalDiscount untuk menghitung
  // discount_amount dari discount_rate. Wajib terpisah dari net_amount/tax_amount
  // di bawah (yang sudah hasil alokasi) karena kalau basis diskon ikut memakai
  // angka yang sudah terpotong, discount_rate 10% akan memotong basis yang sudah
  // menyusut di setiap render -- basis "menyusut" terus tiap kali user mengetik.
  const {
    rawNetAmount,
    rawTaxAmount,
    net_amount,
    tax_amount,
    withholding_amount,
    amount,
    previews,
  } = useMemo(
    () => calculatePurchaseOrderAmounts(data, taxRuleVersions),
    [
      data.items,
      data.date,
      data.discount_on,
      data.discount_rate,
      data.discount_amount,
      data.discount_type,
      data.currency?.minor_unit,
      taxRuleVersions,
    ],
  );
  const taxSummary = useMemo(() => summarizeTaxLines(previews), [previews]);

  const itemsRef = useRef(data.items);
  itemsRef.current = data.items;

  const mergeItems = useCallback(
    ({ items, model }) => {
      // Di luar updater `setData` supaya pemberitahuan tidak muncul dua kali.
      const keptEdits = items.some((item) => {
        const existing = (itemsRef.current ?? []).find(
          (row) =>
            row.referenceable_type === model &&
            row.referenceable_id === item.id,
        );
        return (
          existing &&
          item.unordered_quantity > 0 &&
          (Number(existing.quantity) !== Number(item.unordered_quantity) ||
            existing.unit?.id !== item.unit?.id)
        );
      });
      if (keptEdits) {
        gooeyToast.info(t("purchase.purchaseOrder.reimport_kept_quantity"));
      }

      setData((prev) => {
        const oldItems = prev.items ?? [];

        // Buat Map untuk lookup cepat
        const itemMap = new Map(
          oldItems.map((item) => [
            `${item.referenceable_type}_${item.referenceable_id}`,
            item,
          ]),
        );

        items.forEach((item) => {
          const key = `${model}_${item.id}`;
          const newItem = {
            // ...item,
            id: generateRandom(5),
            item: item.item,
            target_warehouse: item.target_warehouse ?? prev.target_warehouse,
            description: item.description,
            required_date: prev.required_date,
            quantity: item.unordered_quantity,
            unit: item.unit,
            referenceable_type: model,
            referenceable_id: item.id,
          };
          if (newItem.quantity <= 0) {
            itemMap.delete(key);
            return;
          }
          const existing = itemMap.get(key);
          // Impor ulang tidak menimpa isian baris yang sudah ada, termasuk kuantitas dan satuannya (W11A-1).
          itemMap.set(key, existing ? { ...newItem, ...existing } : newItem);
        });

        return {
          ...prev,
          items: Array.from(itemMap.values()),
        };
      });
    },
    [setData, t],
  );
  useEffect(() => {
    if (sourceLocked || !loadFrom) return;
    const fetchData = async () => {
      const result = await loadFromModel(
        loadFrom?.model,
        loadFrom?.id,
        loadFrom?.select,
        t,
      );
      if (result) mergeItems(result);
    };
    fetchData().catch(console.error);
  }, [loadFrom, mergeItems, sourceLocked, t]);

  const handleBarcodeSelect = useCallback(
    (selected) => {
      const selectedItem = selected?.item ?? selected;
      const selectedUnit = selected?.unit ?? selected?.default_unit;
      if (!selectedItem || !selectedUnit) return;

      setData((prev) => {
        const items = [...(prev?.items ?? [])];
        const idx = items.findIndex(
          (row) =>
            row?.item?.id === selectedItem?.id &&
            row?.unit?.id === selectedUnit?.id,
        );
        if (idx >= 0) {
          const currentQty = items[idx]?.quantity ?? 0;
          items[idx] = { ...items[idx], quantity: currentQty + 1 };
        } else {
          const newLineId = generateRandom(5);
          const newLine = applyToNewLine(
            {
              id: newLineId,
              item: selectedItem,
              unit: selectedUnit,
              quantity: 1,
              required_date: prev?.required_date,
              target_warehouse: prev?.target_warehouse,
            },
            selectedItem,
            { warehouseField: "target_warehouse" },
          );
          items.push(newLine);
          resolveForNewLine(newLineId, selectedItem, "target_warehouse");
        }
        return { ...prev, items };
      });
    },
    [applyToNewLine, resolveForNewLine, setData],
  );
  const itemColumns = useMemo(() => {
    return [
      {
        name: "item",
        minWidth: 110,
        titleTrans: "purchase.purchaseOrder.columns.item",
        required: true,
        width: 3,
        cell({ dataRow, setData: setRowData, attributes }) {
          return (
            <ItemVariantLinkModel
              placeholder={t("purchase.purchaseOrder.columns.item.placeholder")}
              fields={["is_stock_item"]}
              value={dataRow?.item}
              onValueChange={(val) => {
                const defaultUnit = val?.default_uom;
                const defaultLine = applyToNewLine(
                  { ...dataRow, item: val },
                  val,
                  { warehouseField: "target_warehouse" },
                );
                setRowData({
                  item: val,
                  unit: defaultUnit,
                  conversion_factor: defaultUnit?.conversion_factor,
                  required_date: data.required_date,
                  taxes: defaultLine.taxes ?? [],
                  tax: defaultLine.tax ?? null,
                  tax_rate: defaultLine.tax_rate,
                  target_warehouse: isFieldEdited(
                    dataRow.id,
                    "target_warehouse",
                  )
                    ? defaultLine.target_warehouse
                    : (defaultLine.target_warehouse ?? data.target_warehouse),
                });
                resolveForNewLine(dataRow.id, val, "target_warehouse");
              }}
              {...attributes}
              with={["defaultUom", "item"]}
            />
          );
        },
      },
      {
        name: "target_warehouse",
        titleTrans: "purchase.purchaseOrder.columns.target_warehouse",
        required: true,
        type: "text",
        width: 2,
        cell({ dataRow, data, setData, attributes }) {
          return (
            <WarehouseLinkModel
              disabled={!dataRow?.item}
              rows={1}
              value={data ?? ""}
              onValueChange={(val) => {
                markFieldEdited(dataRow.id, "target_warehouse");
                setData("target_warehouse", val);
              }}
              {...attributes}
            />
          );
        },
      },
      {
        name: "description",
        titleTrans: "purchase.purchaseOrder.columns.description",
        type: "text",
        width: 2,
        cell({ dataRow, data, setData, attributes }) {
          return (
            <Textarea
              disabled={!dataRow?.item}
              rows={1}
              value={data ?? ""}
              onChange={(e) => setData("description", e.target.value)}
              {...attributes}
            />
          );
        },
      },
      {
        name: "required_date",
        titleTrans: "purchase.purchaseOrder.columns.required_date",
        type: "date",
        width: 1,
        cell({ dataRow, data, setData, attributes }) {
          return (
            <DatetimePicker
              {...attributes}
              disabled={!dataRow?.item}
              value={data}
              onValueChange={(value) => {
                setData("required_date", value);
              }}
            />
          );
        },
      },
      {
        name: "quantity",
        minWidth: 64,
        titleTrans: "purchase.purchaseOrder.columns.quantity",
        required: true,
        type: "number",
        width: 1,
        cell({ dataRow, data, setData, attributes }) {
          return (
            <NumberInput
              {...attributes}
              disabled={!dataRow?.item}
              readOnly={
                attributes.readOnly || (dataRow.readOnly && !dataRow.isCustom)
              }
              value={data}
              onValueChange={(value) => {
                setData("quantity", value);
              }}
            />
          );
        },
      },
      {
        name: "unit",
        minWidth: 64,
        titleTrans: "purchase.purchaseOrder.columns.unit",
        cell({ data, setData, attributes, dataRow }) {
          return (
            <ItemUnitLinkModel
              disabled={!dataRow?.item}
              fields={sourceLocked ? ["conversion_factor"] : undefined}
              placeholder={t("purchase.purchaseOrder.columns.unit.placeholder")}
              value={data}
              onValueChange={(val) =>
                setData({
                  unit: val,
                  conversion_factor: val?.conversion_factor,
                })
              }
              {...attributes}
              filters={{
                item_id: dataRow?.item?.item_id,
              }}
            />
          );
        },
      },
      {
        name: "taxes",
        minWidth: 120,
        titleTrans: "purchase.purchaseOrder.columns.tax",
        required: true,
        cell({ setData, attributes, dataRow }, index) {
          const taxError = taxRowError(errors, index);

          return (
            <div className="flex w-full flex-col">
              <TaxLinkModel
                multiple
                fields={["category", "behavior", "rate"]}
                disabled={!dataRow?.item}
                placeholder={t(
                  "purchase.purchaseOrder.columns.tax.placeholder",
                )}
                value={taxesOfRow(dataRow)}
                onValueChange={(val) => {
                  markFieldEdited(dataRow.id, "tax");
                  setData(taxPatch(val ?? []));
                }}
                {...attributes}
                filters={{
                  group: dataRow?.item?.default_tax?.group,
                  ...effectiveTaxFilter(
                    pageProps.taxRuleVersions,
                    data.date,
                    taxesOfRow(dataRow),
                  ),
                }}
              />
              <InputError message={taxError} className="px-1 text-xs" />
            </div>
          );
        },
      },
      {
        name: "rate",
        minWidth: 112,
        titleTrans: "purchase.purchaseOrder.columns.rate",
        required: true,
        cell({ data: value, setData, attributes, dataRow }) {
          return (
            <NumberInput
              disabled={!dataRow?.item}
              currencyCode={data?.currency?.code}
              decimalScale={2}
              value={value}
              onValueChange={(val) => setData("rate", val)}
              {...attributes}
              filters={{
                group: dataRow?.item?.default_rate?.group,
              }}
            />
          );
        },
      },
      {
        // Total harga per baris (rate x quantity), mengikuti kolom gross_amount
        // di form Sales Invoice. Hanya tampilan; basic_amount dihitung server.
        name: "gross_amount",
        minWidth: 112,
        titleTrans: "purchase.purchaseOrder.columns.gross_amount",
        readOnly: true,
        show: true,
        cell({ dataRow, attributes }) {
          return (
            <NumberInput
              {...attributes}
              readOnly
              decimalScale={2}
              currencyCode={data?.currency?.code ?? "default"}
              value={(dataRow?.quantity ?? 0) * (dataRow?.rate ?? 0)}
            />
          );
        },
      },
    ];
  }, [
    applyToNewLine,
    data,
    errors,
    isFieldEdited,
    markFieldEdited,
    resolveForNewLine,
    sourceLocked,
    t,
  ]);
  const sourceColumns = sourceLocked
    ? itemColumns.map((column) => {
        if (column.name === "item") {
          return {
            ...column,
            locked: true,
            minWidth: 220,
            cell: ({ dataRow }) => (
              <div className="min-w-0 px-2 py-1 text-left">
                <span className="block text-xs text-muted-foreground">
                  {dataRow.purchase_request_code}
                </span>
                <span className="block break-words font-medium">
                  {dataRow.item?.name ?? dataRow.item?.code ?? dataRow.item?.id}
                </span>
                {renderSourceWarning?.(dataRow.source_item_id)}
              </div>
            ),
          };
        }
        return column.name === "unit"
          ? { ...column, required: true, locked: true, minWidth: 140 }
          : column;
      })
    : itemColumns;
  // Presisi penuh: kurs kecil tidak boleh tampil 0,00.
  const rateText = data.exchange_rate
    ? formatNumber(data.exchange_rate, numberSeparators(default_number_format))
    : "[?]";

  return (
    <>
      <FormPageContent
        value="detail"
        title={t("purchase.purchaseOrder.detail")}
      >
        <div className="flex flex-col gap-y-4">
          <div className="grid gap-x-4 gap-y-4 md:grid-cols-2">
            <FormInput
              label={t("purchase.purchaseOrder.columns.date")}
              required
              name="date"
            >
              <DatetimePicker
                type="datetime"
                value={data.date}
                onValueChange={changeDate}
              />
            </FormInput>
            <FormInput
              label={t("purchase.purchaseOrder.columns.required_date")}
              required
              name="required_date"
            >
              <DatetimePicker
                type="datetime"
                value={data.required_date}
                onValueChange={(val) => {
                  setData((prev) => {
                    const items = data?.items?.map((item) => {
                      return {
                        ...item,
                        required_date: val,
                      };
                    });

                    return {
                      ...prev,
                      required_date: val,
                      items,
                    };
                  });
                }}
              />
            </FormInput>
            <FormInput
              name="supplier"
              label={t("purchase.purchaseOrder.columns.supplier")}
              required
            >
              <SupplierLinkModel
                value={data.supplier}
                onValueChange={(val) => setData("supplier", val)}
              />
            </FormInput>
          </div>
        </div>
      </FormPageContent>
      <FormPageContent
        value="detail"
        title={t("purchase.purchaseOrder.columns.currency")}
      >
        <div className="grid grid-cols-2 gap-x-4">
          <FormInput
            className="col-start-1"
            label={t("purchase.purchaseOrder.columns.currency")}
            name="currency"
          >
            <CurrencyLinkModel
              placeholder={t(
                "purchase.purchaseOrder.columns.currency.placeholder",
              )}
              value={data.currency}
              onValueChange={(val) => {
                // Kurs lama milik mata uang lama; kosongkan supaya kurs mata uang baru diambil.
                if (val?.code !== data.currency?.code) {
                  setData(
                    "exchange_rate",
                    val?.code === default_currency_id ? 1 : null,
                  );
                }
                setData("currency", val);
              }}
              className="h-8"
            />
          </FormInput>

          {data.currency && data.currency.code != default_currency_id && (
            <FormInput
              description={`1 ${data.currency.code.toUpperCase()} = ${rateText} ${default_currency_id.toUpperCase()}`}
              label={t("purchase.purchaseOrder.columns.exchange_rate")}
              name="exchange_rate"
            >
              <NumberInput
                disabled={!data.currency}
                className="text-left"
                currencyCode={data.currency}
                enableExchangeRate
                exchangeRateDate={data.date}
                onExchangeRate={(result) => {
                  if (result) {
                    setData("exchange_rate", result.rate);
                  }
                }}
                decimalScale={8}
                minDecimalScale={2}
                value={data.exchange_rate}
                onValueChange={(value) => {
                  setData("exchange_rate", value);
                }}
              />
            </FormInput>
          )}
        </div>
      </FormPageContent>
      <FormPageContent
        value="detail"
        title={t("purchase.purchaseOrder.items")}
        actions={
          !sourceLocked &&
          !data.submitted_at && (
            <SelectModel
              from={{
                "App\\Models\\Service\\WorkOrder": {
                  columns: ["code", "date"],
                  columnAlias: {
                    unordered_quantity: "required_quantity",
                  },
                  filters: {
                    status: {
                      jsonDoesntContains: UNUSABLE_SOURCE_STATUSES,
                    },
                  },
                  selects: {
                    items: {
                      filters: {
                        status: "submitted",
                      },
                      columns: [
                        "work_order",
                        "item",
                        "quantity",
                        "required_quantity",
                        "unit",
                      ],
                      fields: ["description"],
                    },
                  },
                },
                "App\\Models\\Purchase\\PurchaseRequest": {
                  columns: ["code", "date", "status"],
                  filters: {
                    status: {
                      jsonDoesntContains: UNUSABLE_SOURCE_STATUSES,
                    },
                  },
                  selects: {
                    items: {
                      filters: {
                        status: "submitted",
                      },
                      columns: [
                        "purchase_request",
                        "item",
                        "quantity",
                        "unordered_quantity",
                        "unit",
                      ],
                      fields: ["description"],
                    },
                  },
                },
              }}
              label={t("purchase.purchaseOrder.import_items")}
              className="w-fit"
              variant="secondary"
              size="sm"
              onSelected={mergeItems}
            />
          )
        }
      >
        <div className="grid grid-cols-2 gap-x-4 gap-y-4">
          {!sourceLocked && (
            <FormInput
              name="barcode"
              label={t("core.form.input_barcode.label")}
            >
              <ItemBarcode
                with={["item", "unit"]}
                onSelect={handleBarcodeSelect}
              />
            </FormInput>
          )}
          <FormInput
            label={t("purchase.purchaseOrder.columns.target_warehouse")}
            name="target_warehouse"
          >
            <WarehouseLinkModel
              placeholder={t(
                "purchase.purchaseOrder.columns.target_warehouse.placeholder",
              )}
              value={data.target_warehouse}
              onValueChange={(val) => {
                headerWarehouseEdited.current = true;
                (data.items ?? []).forEach((item) => {
                  markFieldEdited(item.id, "target_warehouse");
                });
                setData((prev) => {
                  if (!prev.items || prev.items?.length <= 0)
                    return {
                      ...prev,
                      target_warehouse: val,
                    };
                  const newItems = prev.items.map((item) => {
                    return {
                      ...item,
                      target_warehouse: val,
                    };
                  });
                  return {
                    ...prev,
                    items: newItems,
                    target_warehouse: val,
                  };
                });
              }}
            />
          </FormInput>
          <div className="col-span-full">
            <FormTable
              name="PurchaseOrderItems"
              errorKey="items"
              fixedRows={sourceLocked}
              readOnly={disabled}
              columns={sourceColumns}
              value={data?.items}
              valueBefore={dataBefore?.items}
              onValueChange={(v) => setData("items", v)}
              form={
                sourceLocked ? (
                  ({ getColumn }) => (
                    <div className="grid gap-3 md:grid-cols-2">
                      {[
                        "quantity",
                        "unit",
                        "rate",
                        "taxes",
                        "target_warehouse",
                        "required_date",
                        "description",
                      ].map((name) => getColumn(name))}
                    </div>
                  )
                ) : (
                  <ItemForm />
                )
              }
              actions={sourceLocked ? sourceItemActions : undefined}
              mapItem={({ item, dataTable, index }) => {
                // Diskon dokumen (Diskon Tambahan) mengubah discount_amount/tax_amount
                // SETIAP baris secara pro-rata, bukan cuma baris yang sedang di-edit --
                // jadi alokasi dihitung ulang dari seluruh dataTable tiap kali salah
                // satu baris berubah, lalu diambil hasil untuk baris ke-`index` ini saja.
                // basic_amount TIDAK ditimpa di sini -- kolom itu generated (quantity*rate)
                // di server, konsisten dgn App\Services\Finances\DocumentDiscountCalculator::
                // applyToItems() yang menulis discount_amount terpisah, bukan overwrite basic_amount.
                const rows = dataTable ?? [];
                const grossAmounts = rows.map((row, i) =>
                  i === index
                    ? (item.quantity ?? 0) * (item.rate ?? 0)
                    : (row.quantity ?? 0) * (row.rate ?? 0),
                );
                const preview = previewInvoiceLine({
                  grossAmounts,
                  entriesList: rows.map((row, i) =>
                    entriesOf(i === index ? item : row),
                  ),
                  index,
                  discount: {
                    on: data.discount_on,
                    rate: data.discount_rate ?? 0,
                    amount: data.discount_amount ?? 0,
                    latestKey: discountKeyOf(data),
                  },
                  minorUnit: data.currency?.minor_unit,
                });
                return {
                  ...item,
                  discount_amount: preview.discount_amount,
                  tax_amount: preview.tax_amount,
                  withholding_amount: preview.withholding_amount,
                  tax_lines: preview.tax_lines,
                };
              }}
            />
          </div>
          {data?.currency?.code &&
            data?.currency?.code !== default_currency_id && (
              <FormInput
                readOnly
                label={`${t("purchase.purchaseOrder.columns.net_total")} (${default_currency_id.toUpperCase()})`}
              >
                <NumberInput
                  className="text-right"
                  decimalScale={2}
                  value={net_amount * (data?.exchange_rate ?? 1)}
                  currencyCode="default"
                ></NumberInput>
              </FormInput>
            )}
          <FormInput
            readOnly
            label={`${t("purchase.purchaseOrder.columns.net_total")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
            className="col-start-2"
          >
            <NumberInput
              decimalScale={2}
              className="text-right"
              value={net_amount}
              currencyCode={data?.currency?.code ?? "default"}
            ></NumberInput>
          </FormInput>
          {data?.currency?.code &&
            data?.currency?.code !== default_currency_id && (
              <FormInput
                readOnly
                label={`${t("purchase.purchaseOrder.columns.tax_amount")} (${default_currency_id.toUpperCase()})`}
              >
                <NumberInput
                  className="text-right"
                  decimalScale={2}
                  value={tax_amount * (data?.exchange_rate ?? 1)}
                  currencyCode="default"
                ></NumberInput>
              </FormInput>
            )}
          <FormInput
            readOnly
            label={`${t("purchase.purchaseOrder.columns.tax_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
            className="col-start-2"
          >
            <NumberInput
              decimalScale={2}
              className="text-right"
              value={tax_amount}
              currencyCode={data?.currency?.code ?? "default"}
            ></NumberInput>
          </FormInput>
          {taxSummary.length > 1 && (
            <div className="col-start-2 grid gap-y-1" data-testid="tax-summary">
              {taxSummary.map((line) => (
                <div
                  key={`${line.id}|${line.rate}|${line.additive}`}
                  className="flex items-center justify-between px-1 text-sm"
                  data-testid="tax-summary-row"
                >
                  <span>
                    {line.name} ({line.rate}%){line.additive ? "" : " -"}
                  </span>
                  <NumberInput
                    readOnly
                    decimalScale={2}
                    className="w-40 text-right"
                    value={line.tax_amount}
                    currencyCode={data?.currency?.code ?? "default"}
                  />
                </div>
              ))}
            </div>
          )}
          {withholding_amount > 0 && (
            <FormInput
              readOnly
              label={`${t("purchase.purchaseOrder.columns.withholding_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
              className="col-start-2"
            >
              <NumberInput
                decimalScale={2}
                className="text-right"
                value={withholding_amount}
                currencyCode={data?.currency?.code ?? "default"}
              ></NumberInput>
            </FormInput>
          )}
          {data?.currency?.code &&
            data?.currency?.code !== default_currency_id && (
              <FormInput
                readOnly
                label={`${t("purchase.purchaseOrder.columns.total")} (${default_currency_id.toUpperCase()})`}
              >
                <NumberInput
                  className="text-right"
                  decimalScale={2}
                  value={amount * (data?.exchange_rate ?? 1)}
                  currencyCode="default"
                ></NumberInput>
              </FormInput>
            )}
          <FormInput
            readOnly
            label={`${t("purchase.purchaseOrder.columns.total")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
            className="col-start-2"
          >
            <NumberInput
              className="text-right"
              decimalScale={2}
              value={amount}
              currencyCode={data?.currency?.code ?? "default"}
            ></NumberInput>
          </FormInput>
        </div>
      </FormPageContent>
      <AdditionalDiscount
        data={data}
        setData={setData}
        netAmount={net_amount}
        taxAmount={tax_amount}
        rawNetAmount={rawNetAmount}
        rawTaxAmount={rawTaxAmount}
      />

      <FormPageContent
        value="detail"
        title={t("purchase.purchaseOrder.columns.external_note")}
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
      <PaymentSchedule
        readOnly={disabled}
        value={data?.payment_schedules ?? []}
        onValueChange={(v) => setData("payment_schedules", v)}
        additionalData={(value) => {
          const result = {};
          value?.forEach((item) => {
            const payment_amount = (amount * item?.invoice_portion) / 100;

            result[item.id] = {
              payment_amount,
              outstanding_amount: payment_amount,
            };
          });

          return result;
        }}
        date={data?.date}
        currencyCode={data?.currency?.code}
      />
    </>
  );
}

function Form() {
  const form = useFormPage({ date: new Date() }, { trackDefaultValue: false });

  return <PurchaseOrderFields {...form} />;
}

export default Form;
