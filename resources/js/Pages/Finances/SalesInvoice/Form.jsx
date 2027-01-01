import { format } from "date-fns";
import { useShiftTermDates } from "@/lib/shiftTermDates";
import { ACTIVE_VARIANT_FILTER } from "@/lib/activeVariantFilter";
import {
  FormPageContent,
  FormPageContentTitle,
  useFormPage,
} from "@/Pages/Core/FormPage";
import React, { useCallback, useEffect, useMemo, useRef } from "react";
import {
  calculateArray,
  calculateDurationDays,
  calculateRentalAmount,
  generateRandom,
} from "@/lib/utils";
import {
  EMPTY_DEFAULTS,
  defaultTaxesOf,
  taxPatch,
  taxRowError,
  useDocumentDefaults,
} from "@/lib/documentDefaults";
import {
  copiedDiscountType,
  discountKeyOf,
  previewInvoiceLine,
  previewInvoiceLines,
  roundAmount,
  summarizeTaxLines,
} from "@/lib/invoiceTaxPreview";

import AdditionalDiscount from "../Components/AdditionalDiscount";
import BranchLinkModel from "@/Pages/Settings/Branches/BranchLinkModel";
import NumberInput from "@/Components/NumberInput";
import CurrencyLinkModel from "@/Pages/Core/CurrencyLinkModel";
import CustomerLinkModel from "@/Pages/Sales/Customers/CustomerLinkModel";
import DatetimePicker from "@/Components/DatetimePicker";
import { FormCheckbox } from "@/Components/ui/checkbox";
import FormInput from "@/Components/FormInput";
import InputError from "@/Components/InputError";
import FormTable from "@/Components/FormTable";
import ItemForm from "./ItemForm";
import ItemUnitLinkModel from "@/Pages/Inventory/Items/ItemUnitLinkModel";
import SalesOrderItemLinkModel from "@/Pages/Sales/SalesOrders/SalesOrderItemLinkModel";
import PaymentSchedule from "../Components/PaymentSchedule";
import { gooeyToast } from "@/lib/gooeyToast";
import loadOrderPaymentSchedules from "../Components/loadOrderPaymentSchedules";
import SalesInvoiceLinkModel from "./SalesInvoiceLinkModel";
import SalesOrderLinkModel from "@/Pages/Sales/SalesOrders/SalesOrderLinkModel";
import TaxLinkModel from "@/Pages/Finances/Taxes/TaxLinkModel";
import { Textarea } from "@/Components/ui/textarea";
import BaseCurrencyWarning from "@/Pages/Finances/Components/BaseCurrencyWarning";
import usePermission from "@/Hooks/usePermission";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { usePage } from "@inertiajs/react";
import {
  EMPTY_TAX_RULE_VERSIONS,
  effectiveTaxFilter,
  rulesOf,
  showsDppOf,
  taxesOfRow,
} from "@/lib/taxRules";

const ASSET_CLASS = "App\\Models\\Asset\\Asset";
const ITEM_VARIANT_CLASS = "App\\Models\\Inventory\\ItemVariant";

export default function Form() {
  const { t } = useLaravelReactI18n();
  // Baris di luar dokumen sumber (sub model ItemVariant/Asset) butuh izin khusus.
  const canOffSource = usePermission("App\\Models\\Finances\\SalesInvoice").can(
    "manage_off_source_items",
  );
  // Akun pencatatan ditentukan engine saat posting (Finance Fase 2, Task 12.3,
  // Q-P2-23), jadi form tidak meminta maupun mengisi default akun.
  const defaultValue = useCallback(async () => ({ date: new Date() }), []);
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
  } = useDocumentDefaults(defaults, isCreate ? "sales_invoice" : null, {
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
  // basic_amount adalah generated column KOTOR (quantity * price), belum dikurangi diskon dokumen -- net_amount
  // (label "Jumlah Dasar") mengurangi diskon tiap baris (lihat `taxRows`). Baris hasil impor SO membawa
  // basic_amount SO (bukan harga faktur, mis. sewa), jadi quantity * price didahulukan.
  // `items` berisi baris SO, ItemVariant bebas, dan Asset (satu sales_invoice_items).
  const allItems = useMemo(() => data.items ?? [], [data.items]);

  // DPP hanya dijumlahkan dari baris yang SALAH SATU pajak penambahnya berfaktor selain 1/1 (Requirement 12.8, 10.3):
  // baris tanpa pajak atau tanpa pajak berfaktor tidak punya angka DPP. Nilai item = `dpp_amount` (DPP pajak
  // kategori PPN pertama, sama dengan backend).
  // Angka pajak memakai field item bila sudah ada (hasil mapItem atau data server). Baris hasil impor Sales
  // Order atau data yang baru dimuat belum punya `dpp_amount`/`tax_lines`, jadi dipakai pratinjau semua
  // baris (sama dengan Purchase Invoice) sebagai cadangan.
  const entriesList = useMemo(
    () => allItems.map((item) => entriesOf(item)),
    [allItems, entriesOf],
  );
  const grossAmounts = useMemo(
    () => allItems.map((item) => (item?.quantity ?? 0) * (item?.price ?? 0)),
    [allItems],
  );
  // Basis MENTAH (sebelum diskon) untuk AdditionalDiscount menghitung nominal dari persen: tanpa ini panel memakai
  // basic_amount baris (nilai SO, atau kosong pada baris baru), padahal server menyimpan memakai nominal itu.
  const rawNetAmount = useMemo(
    () => grossAmounts.reduce((sum, gross) => sum + gross, 0),
    [grossAmounts],
  );
  const rawTaxAmount = useMemo(
    () =>
      previewInvoiceLines({
        grossAmounts,
        entriesList,
        discount: { on: null },
      }).reduce((sum, line) => sum + line.allocated_tax_amount, 0),
    [grossAmounts, entriesList],
  );
  const previews = useMemo(
    () =>
      previewInvoiceLines({
        grossAmounts,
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
      grossAmounts,
      entriesList,
      data.discount_on,
      data.discount_rate,
      data.discount_amount,
      data.discount_type,
      data.currency?.minor_unit,
      data.sales_order,
    ],
  );
  // Baris impor Sales Order (`sales_order_item`) yang belum dihitung ulang mapItem (belum punya `tax_lines`) masih
  // membawa kolom pajak SO yang dihitung dengan versi aturan SO; untuk baris itu dipakai pratinjau menurut tanggal
  // faktur (temuan verifikasi 45).
  // Mengubah diskon header tidak menghitung ulang baris (`mapItem` hanya jalan bila `items` berubah), jadi selama form
  // bisa diubah dan pernah berdiskon, diskon dan pajak baris diambil dari pratinjau, sama dengan hitungan server.
  const discounted = useRef(false);
  if (data.discount_on) discounted.current = true;
  const useDiscountPreview = !disabled && discounted.current;
  const taxRows = useMemo(
    () =>
      allItems.map((item, i) => {
        const own =
          useDiscountPreview ||
          (item?.sales_order_item && !Array.isArray(item?.tax_lines))
            ? null
            : item;

        return {
          discount_amount: own
            ? (own.discount_amount ?? 0)
            : (previews[i]?.discount_amount ?? 0),
          dpp_amount: own?.dpp_amount ?? previews[i]?.dpp_amount ?? 0,
          tax_amount: own?.tax_amount ?? previews[i]?.tax_amount ?? 0,
          withholding_amount:
            own?.withholding_amount ?? previews[i]?.withholding_amount ?? 0,
          tax_lines: own?.tax_lines ?? previews[i]?.tax_lines ?? [],
        };
      }),
    [allItems, previews, useDiscountPreview],
  );

  const net_amount = useMemo(() => {
    return allItems.reduce(
      (sum, item, i) =>
        sum +
        ((item?.quantity != null && item?.price != null
          ? item.quantity * item.price
          : (item?.basic_amount ?? 0)) -
          taxRows[i].discount_amount),
      0,
    );
  }, [allItems, taxRows]);

  const dpp_amount = useMemo(() => {
    return taxRows.reduce(
      (sum, row, i) =>
        showsDppOf(entriesList[i]) ? sum + row.dpp_amount : sum,
      0,
    );
  }, [taxRows, entriesList]);
  const showDpp = useMemo(
    () => entriesList.some((entries) => showsDppOf(entries)),
    [entriesList],
  );
  // Ringkasan per pajak (nama, tarif, jumlah) dari tiap baris (Requirement 10.4).
  const taxSummary = useMemo(() => summarizeTaxLines(taxRows), [taxRows]);

  const tax_amount = useMemo(() => {
    return calculateArray(taxRows, "tax_amount", "+");
  }, [taxRows]);

  // Pajak withholding dipotong dari total (Requirement 12.4), tampil terpisah.
  const withholding_amount = useMemo(() => {
    return calculateArray(taxRows, "withholding_amount", "+");
  }, [taxRows]);

  // Faktur baru dari SO berdiskon persen: nominal = persen x nilai baris faktur sejak form dibuka (nominal bawaan
  // milik SO penuh; perubahan sesudahnya ditangani AdditionalDiscount). Server menghitung hal yang sama saat simpan.
  useEffect(() => {
    if (data.id || !data.sales_order || !(data.discount_rate > 0)) return;
    if (discountKeyOf(data) === "discount_amount") return;
    const base =
      data.discount_on === "grand_total"
        ? rawNetAmount + rawTaxAmount
        : data.discount_on === "net_total"
          ? rawNetAmount
          : null;
    if (base === null) return;
    const discount_amount = roundAmount((base * data.discount_rate) / 100);
    if (discount_amount !== data.discount_amount) {
      setData((prev) => ({ ...prev, discount_amount }));
    }
  }, [
    data.id,
    data.sales_order,
    data.discount_on,
    data.discount_rate,
    data.discount_amount,
    data.discount_type,
    rawNetAmount,
    rawTaxAmount,
    setData,
  ]);

  // Sama dengan total server (`applyItemTaxes`): diskon dokumen sudah ada di diskon tiap baris.
  const amount = useMemo(() => {
    return roundAmount(
      net_amount + tax_amount - withholding_amount,
      data.currency?.minor_unit,
    );
  }, [net_amount, tax_amount, withholding_amount, data.currency?.minor_unit]);

  // Rental: kalkulasi ulang price item yang masih "running" (belum dikembalikan)
  // saat tanggal cut-off billing diubah user. Item berstatus "completed" tidak
  // ikut dihitung ulang -- durasinya tetap dari shipped_date ke tanggal retur aktual.
  useEffect(() => {
    if (!data.sales_order?.is_rent || !data.rental_cutoff_date) return;

    const recalculateRentalRows = (rows) =>
      rows.map((item) => {
        // Baris tanpa rincian segmen: hanya yang masih berjalan, satu unit sejak tanggal kirim.
        const segments =
          item.rental_segments ??
          (item.rental_status === "running" && item.rental_shipped_date
            ? [{ quantity: 1, start: item.rental_shipped_date }]
            : null);
        if (!segments || !item.rental_monthly_rate) {
          return item;
        }

        // Sama dengan server: tiap segmen dihitung sampai yang paling awal dari cut-off, retur, dan batas celah.
        const periodEnd = item.rental_period_end;
        let durationDays = 0;
        let billedMonths = 0;
        for (const segment of segments) {
          const days = Math.max(
            0,
            Math.min(
              ...[data.rental_cutoff_date, segment.end, periodEnd]
                .filter(Boolean)
                .map((end) => calculateDurationDays(segment.start, end)),
            ),
          );
          durationDays += days;
          billedMonths += segment.quantity * calculateRentalAmount(1, days);
        }
        const orderedQuantity = item.rental_segments
          ? Number(item.sales_order_item?.quantity) || 1
          : 1;
        const pastPeriodEnd =
          periodEnd &&
          calculateDurationDays(periodEnd, data.rental_cutoff_date) > 1;

        return {
          ...item,
          price: (item.rental_monthly_rate * billedMonths) / orderedQuantity,
          rental_duration_days: durationDays,
          rental_billed_until: format(
            new Date(pastPeriodEnd ? periodEnd : data.rental_cutoff_date),
            "yyyy-MM-dd",
          ),
        };
      });

    setData((prev) => ({
      ...prev,
      items: recalculateRentalRows(prev.items ?? []),
    }));
  }, [data.rental_cutoff_date]);

  // Satu tabel Items (spec delivery-note-sales-invoice-off-source-items): kolom item
  // memakai LinkModel multi-model -- utama = baris SO, sub model = ItemVariant dan
  // Asset bebas (di luar SO). Template link dan navigasi mengikuti jenis baris.
  const itemColumns = useMemo(() => {
    // Baris punya sumber SO, atau ItemVariant/Asset bebas.
    const hasSource = (dataRow) =>
      !!(dataRow?.sales_order_item || dataRow?.item || dataRow?.asset);
    // Baris Asset: dari baris SO ber-asset_id, atau Asset bebas.
    const isAssetRow = (dataRow) =>
      !!(
        dataRow?.asset ??
        dataRow?.asset_id ??
        dataRow?.sales_order_item?.asset ??
        dataRow?.sales_order_item?.asset_id
      );

    return [
      {
        name: "item",
        minWidth: 92,
        titleTrans: "finances.salesInvoice.columns.item",
        required: true,
        width: 2,
        cell({ dataRow, setData, attributes }) {
          const assetRow = isAssetRow(dataRow);
          const freeRow = !dataRow.sales_order_item;
          return (
            <SalesOrderItemLinkModel
              placeholder={t("finances.salesInvoice.columns.item.placeholder")}
              value={
                freeRow
                  ? (dataRow.asset ?? dataRow.item ?? null)
                  : dataRow.sales_order_item
              }
              disabled={!data.sales_order}
              mainLabel={t("finances.salesInvoice.columns.item.group_source")}
              subModels={
                !canOffSource
                  ? undefined
                  : [
                      {
                        model: ITEM_VARIANT_CLASS,
                        label: t(
                          "finances.salesInvoice.columns.item.group_item",
                        ),
                        filters: {
                          ...ACTIVE_VARIANT_FILTER,
                          "item.is_fixed_asset": false,
                        },
                        with: ["defaultUom", "item"],
                        disabledAddButton: true,
                      },
                      {
                        model: ASSET_CLASS,
                        label: t(
                          "finances.salesInvoice.columns.item.group_asset",
                        ),
                        group: ["ownership"],
                        // `sold`: aset yang sudah dikirim atas SO ini dan belum
                        // difaktur; server menolak aset terjual lainnya.
                        filters: {
                          status: { jsonContains: ["active", "sold"] },
                        },
                        disabledAddButton: true,
                      },
                    ]
              }
              onValueChange={(val) => {
                // Opsi Asset bebas: dijual, tanpa unit.
                if (val?.thisModel === ASSET_CLASS) {
                  setData({
                    sales_order_item: null,
                    item: null,
                    asset: val,
                    asset_id: val.id,
                    unit: null,
                    conversion_factor: 1,
                    quantity: 1,
                    price: undefined,
                    ...taxPatch(
                      defaultTaxesOf(applyToNewLine(dataRow, null)),
                      false,
                    ),
                    description: undefined,
                  });
                  return;
                }
                // Opsi ItemVariant bebas.
                if (val?.thisModel === ITEM_VARIANT_CLASS) {
                  const rowPatch = {
                    sales_order_item: null,
                    item: val,
                    asset: null,
                    asset_id: null,
                    unit: val.default_uom,
                    conversion_factor: val.default_uom?.conversion_factor ?? 1,
                    quantity: 1,
                    price: undefined,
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
                // Opsi baris SO.
                setData({
                  sales_order_item: val,
                  item: val?.item ?? null,
                  asset: val?.asset ?? null,
                  asset_id: val?.asset_id ?? null,
                  unit: val?.asset_id ? null : val?.unit,
                  conversion_factor: val?.asset_id ? 1 : val?.conversion_factor,
                  quantity: val?.unbilled_quantity,
                  price: val?.price,
                  // Baris SO membawa SEMUA pajak baris sumber (Requirement 10.5).
                  ...taxPatch(defaultTaxesOf(val), false),
                  description: val?.description,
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
                sales_order_id: data.sales_order?.id ?? null,
              }}
              with={["item", "asset", "unit", "tax", "taxes"]}
              fields={[
                "asset_id",
                "unbilled_quantity",
                "price",
                "description",
                "conversion_factor",
              ]}
            />
          );
        },
      },
      {
        name: "description",
        titleTrans: "finances.salesInvoice.columns.description",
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
        titleTrans: "finances.salesInvoice.columns.quantity",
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
        titleTrans: "finances.salesInvoice.columns.unit",
        required: true,
        cell({ data, setData, attributes, dataRow }) {
          return (
            <ItemUnitLinkModel
              disabled={!hasSource(dataRow) || isAssetRow(dataRow)}
              placeholder={t("finances.salesInvoice.columns.unit.placeholder")}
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
                  dataRow?.sales_order_item?.item?.item_id ??
                  dataRow?.item?.item_id,
              }}
            />
          );
        },
      },
      {
        name: "taxes",
        minWidth: 112,
        titleTrans: "finances.salesInvoice.columns.tax",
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
                placeholder={t("finances.salesInvoice.columns.tax.placeholder")}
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
        name: "price",
        minWidth: 108,
        titleTrans: "finances.salesInvoice.columns.price",
        required: true,
        width: 1,
        cell({ data: price, setData, attributes, dataRow }) {
          return (
            <NumberInput
              decimalScale={2}
              currencyCode={data?.currency?.code}
              disabled={!hasSource(dataRow)}
              value={price}
              onValueChange={(val) => {
                setData("price", val);
              }}
              {...attributes}
            />
          );
        },
      },
      {
        name: "gross_amount",
        minWidth: 108,
        titleTrans: "finances.salesInvoice.columns.gross_amount",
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
              value={(dataRow?.quantity ?? 0) * (dataRow?.price ?? 0)}
            />
          );
        },
      },
      {
        // Kolom hanya tampil bila ada baris yang versi aturannya berfaktor selain 1/1; baris tanpa pajak atau
        // berfaktor 1/1 tidak menampilkan angka DPP (Requirement 12.8).
        name: "dpp_amount",
        minWidth: 100,
        titleTrans: "finances.salesInvoice.columns.dpp_amount",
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
    canOffSource,
    data,
    errors,
    isTaxRequired,
    markFieldEdited,
    resolveForNewLine,
    entriesOf,
    showDpp,
    t,
  ]);

  // basic_amount TIDAK ditimpa di sini -- generated (quantity*price) di server.
  // tax_amount dihitung dari basis DPP Nilai Lain SETELAH dikurangi discount_amount,
  // konsisten dgn DocumentDiscountCalculator::invoiceItemDiscounts().
  // SalesInvoiceItem tidak punya kolom amount (beda dari PurchaseInvoiceItem), jadi
  // tidak diisi di sini. Alokasi diskon memakai seluruh baris tabel (`dataTable`).
  const mapItem = ({ item, dataTable, index }) => {
    const rows = dataTable ?? [];
    const grossAmounts = rows.map((row, i) =>
      i === index
        ? (item.quantity ?? 0) * (item.price ?? 0)
        : (row.quantity ?? 0) * (row.price ?? 0),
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
    };
  };

  return (
    <>
      <FormPageContent value="detail" title={t("finances.salesInvoice.detail")}>
        <BaseCurrencyWarning />
        <div className="grid gap-x-4 gap-y-4 md:grid-cols-2 [&>div]:grid [&>div]:gap-y-4 [&>div]:grid-cols-1 [&>div]:content-start">
          <div>
            <FormInput
              name="date"
              label={t("finances.salesInvoice.columns.date")}
            >
              <DatetimePicker
                type="datetime"
                value={data?.date}
                onValueChange={changeDate}
              />
            </FormInput>
            <FormInput
              label={t("finances.salesInvoice.columns.sales_order")}
              required
              disabled={data.is_return && !data.sales_order}
              readOnly={data.is_return}
              name="sales_order"
            >
              <SalesOrderLinkModel
                filters={{
                  date: {
                    "<=": data?.date ?? new Date().toISOString(),
                  },
                  status: {
                    jsonContains: ["to_bill"],
                  },
                }}
                placeholder={t(
                  "finances.salesInvoice.columns.sales_order.placeholder",
                )}
                with={[
                  "items",
                  "customer",
                  "customerBranch",
                  "currency",
                  "items.item",
                  "items.asset",
                  "items.tax",
                  "items.taxes",
                  "items.unit",
                  "paymentSchedules",
                  "paymentSchedules.paymentMethod",
                ]}
                fields={[
                  "items.asset_id",
                  "amount",
                  "discount_on",
                  "discount_rate",
                  "discount_amount",
                  "exchange_rate",
                  "external_note",
                  "is_rent",
                  "items.unit",
                  "items.tax",
                  "items.quantity",
                  "items.unbilled_quantity",
                  "items.description",
                  "items.price",
                  "items.basic_amount",
                  "items.tax_rate",
                  "items.tax_amount",
                  "items.conversion_factor",
                ]}
                value={data.sales_order}
                onValueChange={(val) => {
                  const salesOrderRows = val?.items?.map((item) => {
                    return {
                      ...item,
                      id: generateRandom(8),
                      sales_order_item: { id: item.id, ...item },
                      quantity: item.unbilled_quantity ?? item.quantity,
                      // Invoice dari SO membawa SEMUA pajak baris order (Requirement 10.5).
                      ...taxPatch(defaultTaxesOf(item), false),
                      amount: item.basic_amount + item.tax_amount,
                    };
                  });
                  setData((prev) => {
                    return {
                      ...prev,
                      id: generateRandom(5),
                      sales_order: val,
                      customer: val?.customer,
                      customer_branch: val?.customer_branch,
                      currency: val?.currency,
                      items: salesOrderRows ?? [],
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
                          prev.sales_order?.id === val.id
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
            {data.sales_order?.is_rent && (
              <FormInput
                name="rental_cutoff_date"
                label={t("finances.salesInvoice.columns.rental_cutoff_date")}
              >
                <DatetimePicker
                  type="datetime"
                  value={data?.rental_cutoff_date ?? new Date()}
                  onValueChange={(val) => {
                    setData("rental_cutoff_date", val);
                  }}
                />
              </FormInput>
            )}
            <FormInput
              className="col-start-1"
              label={t("finances.salesInvoice.currency")}
              name="currency"
              readOnly
              disabled={!data.sales_order}
            >
              <CurrencyLinkModel
                placeholder={t("finances.salesInvoice.currency.placeholder")}
                value={data.currency}
                onValueChange={(val) => {
                  setData("currency", val);
                }}
              />
            </FormInput>

            {data?.currency?.code &&
              data.currency.code !== default_currency_id && (
                <FormInput
                  label={t("finances.salesInvoice.exchange_rate")}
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
                    "finances.salesInvoice.exchange_rate_override_reason",
                  )}
                  name="exchange_rate_override_reason"
                >
                  <Textarea
                    aria-label={t(
                      "finances.salesInvoice.exchange_rate_override_reason",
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
              label={t("finances.salesInvoice.columns.is_return")}
              checked={data.is_return}
              valueBefore={dataBefore?.is_return}
              onCheckedChange={(val) => {
                setData((prev) => ({
                  ...prev,
                  is_return: val,
                  sales_order: undefined,
                  customer: undefined,
                  customer_branch: undefined,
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
                label={t("finances.salesInvoice.columns.return_against")}
                name="return_against"
                required
              >
                <SalesInvoiceLinkModel
                  filters={{
                    date: {
                      "<=": data?.date ?? new Date().toISOString(),
                    },
                    status: {
                      jsonContains: ["unpaid", "partially_paid", "paid"],
                    },
                  }}
                  with={[
                    "customer",
                    "customerBranch",
                    "salesOrder",
                    "debitAccount",
                    "currency",
                    "items",
                    "items.item",
                    "items.asset",
                    "items.tax",
                    "items.taxes",
                    "items.unit",
                  ]}
                  fields={[
                    "items.asset_id",
                    "items.price",
                    "items.basic_amount",
                    "items.tax_rate",
                    "items.tax_amount",
                  ]}
                  value={data.return_against}
                  onValueChange={(val) => {
                    const returnRows = val?.items?.map((item) => {
                      return {
                        ...item,
                        id: generateRandom(8),
                        return_against_item_id: item.id,
                      };
                    });
                    setData((prev) => ({
                      ...prev,
                      return_against: val,
                      sales_order: val?.sales_order,
                      customer: val?.customer,
                      customer_branch: val?.customer_branch,
                      currency: val?.currency,
                      exchange_rate: val?.exchange_rate,
                      discount_on: val?.discount_on,
                      discount_type: copiedDiscountType(val),
                      discount_rate: val?.discount_rate,
                      discount_amount: val?.discount_amount,
                      items: returnRows ?? [],
                    }));
                  }}
                />
              </FormInput>
            )}
            <FormInput
              className="col-start-1"
              label={t("finances.salesInvoice.customer")}
              required={true}
              name="customer"
              readOnly
              disabled={!data.sales_order}
            >
              <CustomerLinkModel
                with={["branches"]}
                fields={["branches.is_main_branch"]}
                value={data.customer}
                onValueChange={(val) => {
                  if (val?.branches?.length <= 1) {
                    setData("customer_branch", val.branches?.[0]);
                  }
                  setData("customer", val);
                }}
              />
            </FormInput>

            <FormInput
              label={t("finances.salesInvoice.branch")}
              required
              name="customer_branch"
              readOnly
            >
              <BranchLinkModel
                disabled={!data.customer}
                value={data.customer_branch}
                onValueChange={(val) => setData("customer_branch", val)}
                disabledNavigation={true}
                filters={{
                  branchable_type: "App\\Models\\Sales\\Customer",
                  branchable_id: data.customer?.id ?? null,
                }}
              />
            </FormInput>
          </div>
        </div>
      </FormPageContent>
      <FormPageContent value="detail" title={t("finances.salesInvoice.items")}>
        <FormPageContentTitle className="flex items-center justify-between gap-x-4">
          {t("finances.salesInvoice.items")}
        </FormPageContentTitle>
        <div className="grid grid-cols-2 gap-x-4 gap-y-4">
          <FormTable
            name="SalesInvoiceItems"
            errorKey="items"
            className="col-start-1 col-span-2"
            form={<ItemForm />}
            columns={itemColumns}
            value={data?.items ?? []}
            valueBefore={dataBefore?.items}
            onValueChange={(v) => setData("items", v)}
            mapItem={mapItem}
          />
          {data?.currency?.code &&
            data?.currency?.code !== default_currency_id && (
              <FormInput
                readOnly
                label={`${t("finances.salesInvoice.columns.basic_amount")} (${default_currency_id.toUpperCase()})`}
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
            label={`${t("finances.salesInvoice.columns.basic_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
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
                    label={`${t("finances.salesInvoice.columns.dpp_amount")} (${default_currency_id.toUpperCase()})`}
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
                label={`${t("finances.salesInvoice.columns.dpp_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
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
                label={`${t("finances.salesInvoice.columns.tax_amount")} (${default_currency_id.toUpperCase()})`}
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
            label={`${t("finances.salesInvoice.columns.tax_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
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
                    label={`${t("finances.salesInvoice.columns.withholding_amount")} (${default_currency_id.toUpperCase()})`}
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
                label={`${t("finances.salesInvoice.columns.withholding_amount")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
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
                label={`${t("finances.salesInvoice.columns.total")} (${default_currency_id.toUpperCase()})`}
              >
                <NumberInput
                  className="text-right"
                  decimalScale={2}
                  value={
                    (net_amount + tax_amount - withholding_amount) *
                    (data?.exchange_rate ?? 1)
                  }
                  currencyCode="default"
                ></NumberInput>
              </FormInput>
            )}
          <FormInput
            readOnly
            label={`${t("finances.salesInvoice.columns.total")} (${(data?.currency?.code ?? default_currency_id).toUpperCase()})`}
            className="col-start-2"
          >
            <NumberInput
              className="text-right"
              decimalScale={2}
              value={net_amount + tax_amount - withholding_amount}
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
        title={t("finances.salesInvoice.columns.external_note")}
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
