import {
  FormPageContent,
  FormPageContentTitle,
  useFormPage,
} from "@/Pages/Core/FormPage";
import { useShiftTermDates } from "@/lib/shiftTermDates";
import { ACTIVE_VARIANT_FILTER } from "@/lib/activeVariantFilter";
import React, { useCallback, useEffect, useMemo, useRef } from "react";
import { calculateArray, generateRandom } from "@/lib/utils";
import {
  EMPTY_DEFAULTS,
  defaultTaxesOf,
  taxPatch,
  taxRowError,
  useDocumentDefaults,
} from "@/lib/documentDefaults";

import AssetCompletionRowBadge from "@/Pages/Asset/Assets/AssetCompletionRowBadge";
import AdditionalDiscount from "../Components/AdditionalDiscount";
import NumberInput from "@/Components/NumberInput";
import CurrencyLinkModel from "@/Pages/Core/CurrencyLinkModel";
import DatetimePicker from "@/Components/DatetimePicker";
import { FormCheckbox } from "@/Components/ui/checkbox";
import FormInput from "@/Components/FormInput";
import FormTable from "@/Components/FormTable";
import InputError from "@/Components/InputError";
import ItemForm from "./ItemForm";
import ItemUnitLinkModel from "@/Pages/Inventory/Items/ItemUnitLinkModel";
import PurchaseOrderItemLinkModel from "@/Pages/Purchase/PurchaseOrders/PurchaseOrderItemLinkModel";
import PaymentSchedule from "../Components/PaymentSchedule";
import { gooeyToast } from "@/lib/gooeyToast";
import loadOrderPaymentSchedules from "../Components/loadOrderPaymentSchedules";
import PurchaseInvoiceLinkModel from "../PurchaseInvoice/PurchaseInvoiceLinkModel";
import PurchaseOrderLinkModel from "@/Pages/Purchase/PurchaseOrders/PurchaseOrderLinkModel";
import SupplierLinkModel from "@/Pages/Purchase/Suppliers/SupplierLinkModel";
import TaxLinkModel from "@/Pages/Finances/Taxes/TaxLinkModel";
import { Textarea } from "@/Components/ui/textarea";
import { useLaravelReactI18n } from "laravel-react-i18n";
import BaseCurrencyWarning from "@/Pages/Finances/Components/BaseCurrencyWarning";
import { usePage } from "@inertiajs/react";
import { Input } from "@/Components/ui/input";
import {
  EMPTY_TAX_RULE_VERSIONS,
  effectiveTaxFilter,
  rulesOf,
  showsDppOf,
  taxesOfRow,
} from "@/lib/taxRules";
import {
  allocationLine,
  previewInvoiceLine,
  copiedDiscountType,
  discountKeyOf,
  previewInvoiceLines,
  roundAmount,
  summarizeTaxLines,
} from "@/lib/invoiceTaxPreview";

const ITEM_VARIANT_MODEL = "App\\Models\\Inventory\\ItemVariant";
const RECEIPT_ITEM_MODEL = "App\\Models\\Purchase\\PurchaseReceiptOffPoItem";

// Baris invoice punya salah satu dari tiga sumber (spec purchase-invoice-off-po-items):
// PO Item (normal), baris receipt di luar PO, atau item bebas (ItemVariant).
const hasSource = (row) =>
  !!(row?.purchase_order_item || row?.purchase_receipt_item || row?.item);

// Sumber lain dikosongkan tiap kali item baris diganti.
const SOURCE_RESET = {
  purchase_order_item: null,
  purchase_order_item_id: null,
  purchase_receipt_item: null,
  item: null,
};

export default function Form() {
  // Akun pencatatan ditentukan engine saat posting (Finance Fase 2, Task 12.3,
  // Q-P2-23), jadi form tidak meminta maupun mengisi default akun.
  const defaultValue = useCallback(async () => ({ date: new Date() }), []);
  const { t } = useLaravelReactI18n();
  const { data, setData, disabled, dataBefore, isCreate, errors } = useFormPage(
    defaultValue,
    {
      notUseWhenCreate: true,
    },
  );
  const changeDate = useShiftTermDates(setData, data?.date);

  const pageProps = usePage().props;
  // Kosong bila perusahaan belum punya mata uang dasar: form tetap terbuka dengan peringatan (BaseCurrencyWarning).
  const default_currency_id = pageProps.preferences?.default_currency_id ?? "";
  const fixedAssets = pageProps.fixedAssets;
  const purchaseInvoiceId = pageProps.purchaseInvoice?.id;
  const defaults = pageProps.defaults ?? EMPTY_DEFAULTS;
  // Faktor DPP, tarif, dan perilaku pajak dari versi aturan server (Requirement 12.8), bukan konstanta klien.
  const taxRuleVersions = pageProps.taxRuleVersions ?? EMPTY_TAX_RULE_VERSIONS;
  // Pajak majemuk per item: versi aturan di-resolve PER pajak baris (Requirement 10.2).
  const entriesOf = useCallback(
    (row) => rulesOf(row, taxRuleVersions, data?.date),
    [taxRuleVersions, data?.date],
  );
  const {
    applyToNewLine,
    applyPaymentTerm,
    resolveForNewLine,
    markFieldEdited,
    isTaxRequired,
  } = useDocumentDefaults(defaults, isCreate ? "purchase_invoice" : null, {
    items: data.items,
    setData,
    multiTax: true,
  });
  const paymentDefaultsApplied = useRef(false);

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
  // BUKAN dari calculateArray(data.items, "basic_amount"/"dpp_amount"/
  // "tax_amount", "+") seperti sebelumnya. Alasan: kolom basic_amount/
  // dpp_amount/tax_amount di data.items hanya di-refresh oleh mapItem milik
  // FormTable, dan mapItem itu cuma jalan ulang saat REFERENSI array `items`
  // berubah (lihat FormTable.jsx useEffect di applyMapItem) -- bukan saat
  // discount_on/discount_rate/discount_amount berubah sendirian di panel
  // "Diskon Tambahan". Kalau header ikut bergantung ke kolom per-item itu,
  // Jumlah Dasar/DPP/Pajak/Total jadi tidak reaktif saat user mengetik diskon
  // tanpa menyentuh baris item -- baru berubah setelah dokumen disimpan (bug
  // yang diperbaiki di sini). Menghitung ulang di sini membuat header selalu
  // reaktif terlepas dari kapan mapItem terakhir jalan. Pola ini identik dgn
  // PurchaseOrders/Form.jsx & SalesOrders/Form.jsx.
  //
  // .filter((item) => item?.purchase_order_item) membuang baris kosong yang
  // selalu disisakan FormTable di akhir tabel -- purchase_order_item dipakai
  // sebagai penanda baris terisi karena PurchaseInvoiceRequest mewajibkan
  // items.*.purchase_order_item.id, jadi tiap baris PI yang sah pasti punya
  // field itu (sejajar dgn filter `item?.item` di PurchaseOrders/Form.jsx).
  // Pratinjau per baris terisi: pajak berversi PER pajak (pajak majemuk, Requirement 10.2), alokasi diskon dokumen
  // sekali untuk semua baris. Rumus sama dengan backend (DocumentDiscountCalculator + InvoiceItemTaxCalculator).
  const filledItems = useMemo(
    () => (data.items ?? []).filter((item) => hasSource(item)),
    [data.items],
  );
  const entriesList = useMemo(
    () => filledItems.map((item) => entriesOf(item)),
    [filledItems, entriesOf],
  );
  const rawLines = useMemo(
    () =>
      filledItems.map((item, i) =>
        allocationLine((item.quantity ?? 0) * (item.rate ?? 0), entriesList[i]),
      ),
    [filledItems, entriesList],
  );

  const rawNetAmount = useMemo(() => {
    return calculateArray(rawLines, "basic_amount", "+");
  }, [rawLines]);

  // Basis MENTAH (sebelum diskon) -- dipakai AdditionalDiscount untuk
  // menghitung discount_amount dari discount_rate. Wajib terpisah dari
  // tax_amount hasil alokasi di bawah karena kalau basis diskon ikut memakai
  // angka yang sudah terpotong, basis akan menyusut terus tiap kali fungsi
  // setDiscount di AdditionalDiscount terpanggil ulang.
  //
  // Beda dari PurchaseOrders/SalesOrders: pajak Purchase Invoice dihitung di
  // atas basis DPP (basic_amount * faktor DPP versi aturan pajak baris),
  // bukan basic_amount langsung. Pajak withholding tidak menambah total.
  const rawTaxAmount = useMemo(() => {
    return previewInvoiceLines({
      grossAmounts: rawLines.map((line) => line.basic_amount),
      entriesList,
      discount: { on: null },
    }).reduce((sum, line) => sum + line.allocated_tax_amount, 0);
  }, [rawLines, entriesList]);

  const previews = useMemo(
    () =>
      previewInvoiceLines({
        grossAmounts: rawLines.map((line) => line.basic_amount),
        entriesList,
        discount: {
          on: data.discount_on,
          rate: data.discount_rate ?? 0,
          amount: data.discount_amount ?? 0,
          latestKey: discountKeyOf(data),
        },
        minorUnit: data.currency?.minor_unit,
      }),
    [
      rawLines,
      entriesList,
      data.discount_on,
      data.discount_rate,
      data.discount_amount,
      data.discount_type,
      data.currency?.minor_unit,
    ],
  );

  // net_amount ("Jumlah Dasar") = basic_amount hasil alokasi diskon per baris
  // -- ekuivalen dengan formula lama (basic_amount - discount_amount), karena
  // allocateDiscount sudah mengurangkan porsi diskon di dalamnya.
  const net_amount = useMemo(() => {
    return calculateArray(previews, "net_amount", "+");
  }, [previews]);

  // DPP hanya dihitung untuk baris yang SALAH SATU pajak penambahnya berfaktor selain 1/1 (Requirement 12.8, 10.3);
  // nilai baris = DPP pajak berkategori PPN pertama (sama dengan backend).
  const dpp_amount = useMemo(() => {
    return previews.reduce(
      (sum, preview, i) =>
        showsDppOf(entriesList[i]) ? sum + preview.dpp_amount : sum,
      0,
    );
  }, [previews, entriesList]);
  const showDpp = useMemo(
    () => entriesList.some((entries) => showsDppOf(entries)),
    [entriesList],
  );

  // Pajak withholding dipotong dari total (Requirement 12.4), tampil terpisah.
  const withholding_amount = useMemo(() => {
    return calculateArray(previews, "withholding_amount", "+");
  }, [previews]);

  const tax_amount = useMemo(() => {
    return calculateArray(previews, "tax_amount", "+");
  }, [previews]);

  // Ringkasan per pajak (nama, tarif, jumlah) -- Requirement 10.4.
  const taxSummary = useMemo(() => summarizeTaxLines(previews), [previews]);

  // amount = net_amount + tax_amount - withholding_amount, ekuivalen dengan formula mapItem
  // (grossAmounts[index] - discountForLine + tax_amount) karena
  // gross - discountForLine persis basic_amount hasil alokasi per baris.
  const amount = useMemo(
    () =>
      roundAmount(
        net_amount + tax_amount - withholding_amount,
        data.currency?.minor_unit,
      ),
    [net_amount, tax_amount, withholding_amount, data.currency?.minor_unit],
  );

  // Id ItemVariant semua PO Item: menyaring sub model "Item Lainnya" supaya item
  // yang sudah ada di PO tak muncul dobel di dropdown (dedupe di sisi form).
  const poVariantIds = (data.purchase_order?.items ?? [])
    .map((poItem) => poItem.item?.id ?? poItem.item_id)
    .filter(Boolean);
  const poVariantIdsKey = poVariantIds.join(",");

  const itemColumns = useMemo(() => {
    return [
      {
        name: "purchase_order_item",
        minWidth: 92,
        titleTrans: "finances.purchaseInvoice.columns.item",
        required: true,
        width: 2,
        cell({ dataRow, setData, attributes }) {
          return (
            <div className="flex items-center w-full">
              <PurchaseOrderItemLinkModel
                placeholder={t(
                  "finances.purchaseInvoice.columns.item.placeholder",
                )}
                value={
                  dataRow.purchase_order_item ??
                  dataRow.purchase_receipt_item ??
                  dataRow.item ??
                  null
                }
                disabled={!data.purchase_order}
                onValueChange={(val) => {
                  if (val?.thisModel === RECEIPT_ITEM_MODEL) {
                    // Baris receipt di luar PO: rate wajib diisi user (tak ada harga PO).
                    setData({
                      ...SOURCE_RESET,
                      purchase_receipt_item: val,
                      item: val.item ?? null,
                      unit: val.unit,
                      conversion_factor: val.conversion_factor,
                      quantity: val.quantity,
                      rate: undefined,
                      ...taxPatch([], false),
                      description: val.description,
                    });
                    return;
                  }
                  if (val?.thisModel === ITEM_VARIANT_MODEL) {
                    // Item bebas (belum diterima): satuan default varian.
                    const rowPatch = {
                      ...SOURCE_RESET,
                      item: val,
                      unit: val.default_uom ?? null,
                      conversion_factor: val.default_uom?.conversion_factor,
                      quantity: 1,
                      rate: undefined,
                      description: undefined,
                    };
                    const defaultLine = applyToNewLine(
                      { ...dataRow, ...rowPatch },
                      val,
                    );
                    setData({
                      ...rowPatch,
                      taxes: defaultLine.taxes ?? [],
                      tax: defaultLine.tax ?? null,
                      tax_rate: defaultLine.tax_rate,
                    });
                    resolveForNewLine(dataRow.id, val);
                    return;
                  }
                  setData({
                    ...SOURCE_RESET,
                    purchase_order_item: val,
                    unit: val?.unit,
                    conversion_factor: val?.conversion_factor,
                    quantity: val?.unbilled_quantity,
                    rate: val?.rate,
                    // Baris PO membawa SEMUA pajak baris sumber (Requirement 10.5).
                    ...taxPatch(defaultTaxesOf(val), false),
                    description: val?.description,
                  });
                }}
                {...attributes}
                as="item:item.item_id"
                canNavigation="App\Models\Inventory\Item"
                filters={{
                  purchase_order_id: data.purchase_order?.id ?? null,
                  unbilled_quantity: { ">": 0 },
                }}
                with={["item", "unit", "tax", "taxes"]}
                fields={[
                  "unbilled_quantity",
                  "rate",
                  "description",
                  "conversion_factor",
                ]}
                mainLabel={t("finances.purchaseInvoice.columns.item.group_po")}
                subModels={[
                  {
                    model: RECEIPT_ITEM_MODEL,
                    label: t(
                      "finances.purchaseInvoice.columns.item.group_receipt",
                    ),
                    filters: {
                      purchase_order_id: data.purchase_order?.id ?? null,
                    },
                    with: ["item", "unit"],
                    fields: ["description", "conversion_factor"],
                    disabledNavigation: true,
                    disabledAddButton: true,
                  },
                  {
                    model: ITEM_VARIANT_MODEL,
                    label: t(
                      "finances.purchaseInvoice.columns.item.group_other",
                    ),
                    // Item yang sudah ada di PO ditagih lewat PO Item, bukan di sini.
                    filters: {
                      ...ACTIVE_VARIANT_FILTER,
                      ...(poVariantIds.length && {
                        id: { notIn: poVariantIds },
                      }),
                    },
                    with: ["defaultUom"],
                    fields: ["default_uom"],
                    as: "item:item_id",
                    canNavigation: "App\\Models\\Inventory\\Item",
                    disabledAddButton: true,
                  },
                ]}
              />
              <AssetCompletionRowBadge
                fixedAssets={fixedAssets}
                sourceItemId={dataRow.id}
                sourceItemIdKey="purchase_invoice_item_id"
                sourceDocumentType="purchase_invoice"
                sourceDocumentId={purchaseInvoiceId}
              />
            </div>
          );
        },
      },
      {
        name: "description",
        titleTrans: "finances.purchaseInvoice.columns.description",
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
        name: "quantity",
        minWidth: 64,
        titleTrans: "finances.purchaseInvoice.columns.quantity",
        required: true,
        type: "number",
        width: 1,
        cell({ dataRow, data, setData, attributes }) {
          return (
            <NumberInput
              {...attributes}
              disabled={!hasSource(dataRow)}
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
        minWidth: 60,
        titleTrans: "finances.purchaseInvoice.columns.unit",
        required: true,
        cell({ data, setData, attributes, dataRow }) {
          return (
            <ItemUnitLinkModel
              disabled={!hasSource(dataRow)}
              placeholder={t(
                "finances.purchaseInvoice.columns.unit.placeholder",
              )}
              value={data}
              onValueChange={(val) =>
                setData({
                  unit: val,
                  conversion_factor: val?.conversion_factor,
                })
              }
              {...attributes}
              filters={{
                item_id:
                  dataRow?.purchase_order_item?.item?.item_id ??
                  dataRow?.purchase_receipt_item?.item?.item_id ??
                  dataRow?.item?.item_id,
              }}
            />
          );
        },
      },
      {
        name: "taxes",
        minWidth: 112,
        titleTrans: "finances.purchaseInvoice.columns.tax",
        required: true,
        width: 1,
        cell({ setData, attributes, dataRow }, index) {
          const taxError = taxRowError(errors, index);

          return (
            <div className="flex w-full flex-col">
              <TaxLinkModel
                multiple
                fields={["category", "behavior", "rate"]}
                disabled={!hasSource(dataRow)}
                placeholder={t(
                  "finances.purchaseInvoice.columns.tax.placeholder",
                )}
                value={taxesOfRow(dataRow)}
                onValueChange={(val) => {
                  markFieldEdited(dataRow.id, "tax");
                  setData(taxPatch(val ?? []));
                }}
                {...attributes}
                required={attributes.required && isTaxRequired(dataRow.id)}
                filters={effectiveTaxFilter(
                  pageProps.taxRuleVersions,
                  data.date,
                  taxesOfRow(dataRow),
                )}
              />
              <InputError message={taxError} className="px-1 text-xs" />
            </div>
          );
        },
      },
      {
        name: "rate",
        minWidth: 108,
        titleTrans: "finances.purchaseInvoice.columns.rate",
        required: true,
        width: 1,
        cell({ data: rate, setData, attributes, dataRow }) {
          return (
            <NumberInput
              decimalScale={2}
              currencyCode={data?.currency?.code}
              disabled={!hasSource(dataRow)}
              value={rate}
              onValueChange={(val) => {
                setData("rate", val);
              }}
              {...attributes}
            />
          );
        },
      },
      {
        // Total harga per baris (rate x quantity), mengikuti kolom gross_amount
        // di form Sales Invoice.
        name: "gross_amount",
        minWidth: 108,
        titleTrans: "finances.purchaseInvoice.columns.gross_amount",
        readOnly: true,
        show: true,
        width: 1,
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
      {
        // dpp_amount per baris diisi mapItem (basic_amount setelah diskon x faktor DPP versi aturan pajak baris).
        // Kolom hanya tampil bila ada baris yang versi aturannya berfaktor selain 1/1, dan baris tanpa pajak atau
        // berfaktor 1/1 tidak menampilkan angka DPP (Requirement 12.8).
        name: "dpp_amount",
        minWidth: 100,
        titleTrans: "finances.purchaseInvoice.columns.dpp_amount",
        readOnly: true,
        show: showDpp,
        width: 1,
        cell({ data: dppAmount, dataRow, attributes }) {
          if (!showsDppOf(entriesOf(dataRow))) return null;
          return (
            <NumberInput
              {...attributes}
              readOnly
              decimalScale={2}
              currencyCode={data?.currency?.code ?? "default"}
              value={dppAmount ?? 0}
            />
          );
        },
      },
    ];
  }, [
    applyToNewLine,
    data,
    fixedAssets,
    markFieldEdited,
    poVariantIdsKey,
    resolveForNewLine,
    entriesOf,
    errors,
    isTaxRequired,
    showDpp,
  ]);

  return (
    <>
      <FormPageContent
        value="detail"
        title={t("finances.purchaseInvoice.detail")}
      >
        <BaseCurrencyWarning />
        <div className="grid gap-x-4 gap-y-4 md:grid-cols-2 [&>div]:grid [&>div]:gap-y-4 [&>div]:grid-cols-1 [&>div]:content-start">
          <div>
            <FormInput
              name="date"
              label={t("finances.purchaseInvoice.columns.date")}
              required
            >
              <DatetimePicker
                type="datetime"
                value={data?.date}
                onValueChange={changeDate}
              />
            </FormInput>

            <FormInput
              label={t("finances.purchaseInvoice.columns.purchase_order")}
              required
              disabled={data.is_return && !data.purchase_order}
              readOnly={data.is_return}
              name="purchase_order"
            >
              <PurchaseOrderLinkModel
                disabledAddButton
                filters={{ status: { jsonDoesntContains: ["completed"] } }}
                placeholder={t(
                  "finances.purchaseInvoice.columns.purchase_order.placeholder",
                )}
                with={[
                  "items",
                  "supplier",
                  "currency",
                  "items.item",
                  "items.tax",
                  "items.taxes",
                  "items.unit",
                  "paymentSchedules",
                  "paymentSchedules.paymentMethod",
                ]}
                fields={[
                  "amount",
                  "discount_on",
                  "discount_rate",
                  "discount_amount",
                  "exchange_rate",
                  "external_note",
                  "items.rate",
                  "items.basic_amount",
                  "items.tax_rate",
                  "items.tax_amount",
                  "items.amount",
                  "items.unbilled_quantity",
                  "items.description",
                  "items.conversion_factor",
                  "items.unit",
                  "items.tax",
                ]}
                value={data.purchase_order}
                onValueChange={(val) => {
                  setData((prev) => {
                    return {
                      ...prev,
                      purchase_order: val,
                      supplier: val?.supplier,
                      currency: val?.currency,
                      items: val?.items?.map((item) => {
                        return {
                          id: generateRandom(8),
                          purchase_order_item: item,
                          purchase_order_item_id: item.id,
                          unit: item.unit,
                          // Invoice dari PO membawa SEMUA pajak baris order (Requirement 10.5).
                          ...taxPatch(defaultTaxesOf(item), false),
                          quantity: item.unbilled_quantity ?? 0,
                          rate: item.rate,
                          description: item.description,
                          conversion_factor: item.conversion_factor,
                          amount: item.basic_amount + item.tax_amount,
                        };
                      }),
                      payment_schedules:
                        val?.payment_schedules?.map((paymentSchedule) => {
                          return {
                            ...paymentSchedule,
                            id: generateRandom(8),
                          };
                        }) ?? [],
                      amount: val?.amount,
                      discount_on: val?.discount_on,
                      discount_type: copiedDiscountType(val),
                      discount_rate: val?.discount_rate,
                      discount_amount: val?.discount_amount,
                      exchange_rate: val?.exchange_rate,
                      external_note: val?.external_note,
                    };
                  });
                  if (val?.id && !val.payment_schedules) {
                    loadOrderPaymentSchedules(val.id)
                      .then((schedules) =>
                        setData((prev) =>
                          prev.purchase_order?.id === val.id
                            ? {
                                ...prev,
                                payment_schedules: schedules.map(
                                  (schedule) => ({
                                    ...schedule,
                                    id: generateRandom(8),
                                  }),
                                ),
                              }
                            : prev,
                        ),
                      )
                      .catch(() => {
                        gooeyToast.error(t("core.errors.fetch_failed"));
                      });
                  }
                }}
              />
            </FormInput>
            <FormInput
              name="supplier_invoice"
              label={t("finances.purchaseInvoice.columns.supplier_invoice")}
              required
            >
              <Input
                maxLength={255}
                value={data?.supplier_invoice ?? ""}
                onValueChange={(val) => {
                  setData("supplier_invoice", val);
                }}
              />
            </FormInput>

            <FormInput
              className="col-start-1"
              label={t("finances.purchaseInvoice.currency")}
              name="currency"
              readOnly
              disabled={!data.purchase_order}
            >
              <CurrencyLinkModel
                placeholder={t("finances.purchaseInvoice.currency.placeholder")}
                value={data.currency}
                onValueChange={(val) => {
                  setData("currency", val);
                }}
              />
            </FormInput>

            {data?.currency?.code &&
              data.currency.code !== default_currency_id && (
                <FormInput
                  label={t("finances.purchaseInvoice.exchange_rate")}
                  name="exchange_rate"
                  readOnly
                >
                  <NumberInput
                    className="text-left"
                    decimalScale={8}
                    minDecimalScale={2}
                    value={data.exchange_rate}
                    onValueChange={(value) => {
                      setData("exchange_rate", value);
                    }}
                  />
                </FormInput>
              )}

            {/* Alasan kurs ketikan: hanya untuk pengguna berizin selagi sakelar pelunasan nyala (U-10-2); server yang memutuskan. */}
            {pageProps.rateSettings?.canOverrideRate &&
              data?.currency?.code &&
              data.currency.code !== default_currency_id && (
                <FormInput
                  label={t(
                    "finances.purchaseInvoice.exchange_rate_override_reason",
                  )}
                  name="exchange_rate_override_reason"
                >
                  <Textarea
                    aria-label={t(
                      "finances.purchaseInvoice.exchange_rate_override_reason",
                    )}
                    rows={2}
                    maxLength={500}
                    value={data.exchange_rate_override_reason ?? ""}
                    onChange={(event) =>
                      setData(
                        "exchange_rate_override_reason",
                        event.target.value,
                      )
                    }
                  />
                </FormInput>
              )}
          </div>
          <div>
            <FormCheckbox
              className="mt-8 mb-3"
              label={t("finances.purchaseInvoice.columns.is_return")}
              checked={data.is_return}
              valueBefore={dataBefore?.is_return}
              onCheckedChange={(val) => {
                setData((prev) => ({
                  ...prev,
                  is_return: val,
                  purchase_order: undefined,
                  supplier: undefined,
                  currency: undefined,
                  items: [],
                  payment_schedules: [],
                  amount: 0,
                  discount_on: undefined,
                  discount_type: undefined,
                  discount_rate: undefined,
                  discount_amount: undefined,
                  exchange_rate: undefined,
                  external_note: undefined,
                  return_against: undefined,
                }));
              }}
            />
            {data.is_return && (
              <FormInput
                label={t("finances.purchaseInvoice.columns.return_against")}
                name="return_against"
                required
              >
                <PurchaseInvoiceLinkModel
                  filters={{
                    date: {
                      "<=": data?.date ?? new Date().toISOString(),
                    },
                    status: {
                      jsonContains: ["unpaid", "partially_paid", "paid"],
                    },
                  }}
                  with={[
                    "supplier",
                    "purchaseOrder",
                    "creditAccount",
                    "expenseHeadAccount",
                    "currency",
                    "items",
                    "items.item",
                    "items.tax",
                    "items.taxes",
                    "items.unit",
                  ]}
                  fields={[
                    "items.rate",
                    "items.basic_amount",
                    "items.tax_rate",
                    "items.tax_amount",
                    "items.amount",
                  ]}
                  value={data.return_against}
                  onValueChange={(val) => {
                    setData((prev) => ({
                      ...prev,
                      return_against: val,
                      purchase_order: val?.purchase_order,
                      supplier: val?.supplier,
                      currency: val?.currency,
                      exchange_rate: val?.exchange_rate,
                      discount_on: val?.discount_on,
                      discount_type: copiedDiscountType(val),
                      discount_rate: val?.discount_rate,
                      discount_amount: val?.discount_amount,
                      items: val?.items?.map((item) => {
                        return {
                          ...item,
                          id: generateRandom(8),
                          return_against_item_id: item.id,
                        };
                      }),
                    }));
                  }}
                />
              </FormInput>
            )}
            <FormInput
              className="col-start-1"
              label={t("finances.purchaseInvoice.supplier")}
              required={true}
              name="supplier"
              readOnly
              disabled={!data.purchase_order}
            >
              <SupplierLinkModel with={["branches"]} value={data.supplier} />
            </FormInput>
          </div>
        </div>
      </FormPageContent>
      <FormPageContent
        value="detail"
        title={t("finances.purchaseInvoice.items")}
      >
        <FormPageContentTitle className="flex items-center justify-between gap-x-4">
          {t("finances.purchaseInvoice.items")}
        </FormPageContentTitle>
        <div className="grid grid-cols-2 gap-x-4 gap-y-4">
          <FormTable
            name="PurchaseInvoiceItems"
            errorKey="items"
            className="col-start-1 col-span-2"
            form={<ItemForm />}
            columns={itemColumns}
            value={data?.items ?? []}
            onValueChange={(v) => setData("items", v)}
            mapItem={({ item, dataTable, index }) => {
              // basic_amount TIDAK ditimpa di sini -- generated (quantity*rate) di
              // server. tax_amount/amount dihitung dari basis DPP Nilai Lain SETELAH
              // dikurangi discount_amount, konsisten dgn DocumentDiscountCalculator::
              // invoiceItemDiscounts(). discount_amount sendiri item-level
              // Invoice tidak diedit di form ini (murni carry-over/hasil server) --
              // dipakai apa adanya sebagai basis alokasi ulang saat quantity/rate/tax berubah.
              const rows = dataTable ?? [];
              const grossAmounts = rows.map((row, i) =>
                i === index
                  ? (item.quantity ?? 0) * (item.rate ?? 0)
                  : (row.quantity ?? 0) * (row.rate ?? 0),
              );
              const entriesList = rows.map((row, i) =>
                entriesOf(i === index ? item : row),
              );
              const preview = previewInvoiceLine({
                grossAmounts,
                entriesList,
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
                dpp_amount: preview.dpp_amount,
                tax_amount: preview.tax_amount,
                withholding_amount: preview.withholding_amount,
                tax_lines: preview.tax_lines,
                amount:
                  grossAmounts[index] -
                  preview.discount_amount +
                  preview.tax_amount,
              };
            }}
          />
          {data?.currency?.code &&
            data?.currency?.code !== default_currency_id && (
              <FormInput
                readOnly
                label={`${t("finances.purchaseInvoice.columns.basic_amount")} (${default_currency_id.toUpperCase()})`}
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
            label={`${t("finances.purchaseInvoice.columns.basic_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
            className="col-start-2"
          >
            <NumberInput
              decimalScale={2}
              className="text-right"
              value={net_amount}
              currencyCode={data?.currency?.code ?? "default"}
            ></NumberInput>
          </FormInput>
          {showDpp && (
            <>
              {data?.currency?.code &&
                data?.currency?.code !== default_currency_id && (
                  <FormInput
                    readOnly
                    label={`${t("finances.purchaseInvoice.columns.dpp_amount")} (${default_currency_id.toUpperCase()})`}
                  >
                    <NumberInput
                      className="text-right"
                      decimalScale={2}
                      value={dpp_amount * (data?.exchange_rate ?? 1)}
                      currencyCode="default"
                    ></NumberInput>
                  </FormInput>
                )}
              <FormInput
                readOnly
                label={`${t("finances.purchaseInvoice.columns.dpp_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
                className="col-start-2"
              >
                <NumberInput
                  decimalScale={2}
                  className="text-right"
                  value={dpp_amount}
                  currencyCode={data?.currency?.code ?? "default"}
                ></NumberInput>
              </FormInput>
            </>
          )}
          {data?.currency?.code &&
            data?.currency?.code !== default_currency_id && (
              <FormInput
                readOnly
                label={`${t("finances.purchaseInvoice.columns.tax_amount")} (${default_currency_id.toUpperCase()})`}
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
            label={`${t("finances.purchaseInvoice.columns.tax_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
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
            <div className="grid col-start-2 gap-y-1" data-testid="tax-summary">
              {taxSummary.map((line) => (
                <div
                  key={`${line.id}|${line.rate}|${line.additive}`}
                  className="flex items-center justify-between px-1 text-sm"
                  data-testid="tax-summary-row"
                >
                  <span>
                    {line.name} ({line.rate}%)
                    {line.additive ? "" : " -"}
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
            <>
              {data?.currency?.code &&
                data?.currency?.code !== default_currency_id && (
                  <FormInput
                    readOnly
                    label={`${t("finances.purchaseInvoice.columns.withholding_amount")} (${default_currency_id.toUpperCase()})`}
                  >
                    <NumberInput
                      className="text-right"
                      decimalScale={2}
                      value={withholding_amount * (data?.exchange_rate ?? 1)}
                      currencyCode="default"
                    ></NumberInput>
                  </FormInput>
                )}
              <FormInput
                readOnly
                label={`${t("finances.purchaseInvoice.columns.withholding_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
                className="col-start-2"
              >
                <NumberInput
                  className="text-right"
                  decimalScale={2}
                  value={withholding_amount}
                  currencyCode={data?.currency?.code ?? "default"}
                ></NumberInput>
              </FormInput>
            </>
          )}
          {data?.currency?.code &&
            data?.currency?.code !== default_currency_id && (
              <FormInput
                readOnly
                label={`${t("finances.purchaseInvoice.columns.total")} (${default_currency_id.toUpperCase()})`}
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
            label={`${t("finances.purchaseInvoice.columns.total")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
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
        totalAmount={amount}
      />
      <FormPageContent
        value="detail"
        title={t("finances.purchaseInvoice.columns.external_note")}
        collapsible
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
          value.forEach((item) => {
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
