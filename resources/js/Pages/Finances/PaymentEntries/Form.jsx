import {
  FormPageContent,
  FormPageContentTitle,
  useFormPage,
  useFormPageMeta,
} from "@/Pages/Core/FormPage";
import React, { useCallback, useEffect } from "react";

import { Alert, AlertContent, AlertDescription } from "@/Components/ui/alert";
import { Button } from "@/Components/ui/button";
import NumberInput from "@/Components/NumberInput";
import PaymentAllocationSection from "./PaymentAllocationSection";
import PaymentRateField, {
  RateTrail,
} from "@/Pages/Finances/Components/Settlement/PaymentRateField";
import PaymentSummary from "@/Pages/Finances/Components/Settlement/PaymentSummary";
import {
  previewPayload,
  requestLines,
  splitAllocationErrors,
} from "@/Pages/Finances/Components/Settlement/settlement";
import { usePaymentPreview } from "@/Pages/Finances/Components/Settlement/useSettlementRequests";
import AccountLinkModel from "@/Pages/Finances/Accounts/AccountLinkModel";
import CurrencyLinkModel from "@/Pages/Core/CurrencyLinkModel";
import CustomerLinkModel from "@/Pages/Sales/Customers/CustomerLinkModel";
import DatetimePicker from "@/Components/DatetimePicker";
import FormInput from "@/Components/FormInput";
import FormTable from "@/Components/FormTable";
import LinkModel from "@/Components/LinkModel";
import PaymentMethodLinkModel from "../PaymentMethods/PaymentMethodLinkModel";
import Select from "@/Components/Select";
import SupplierLinkModel from "@/Pages/Purchase/Suppliers/SupplierLinkModel";
import { Textarea } from "@/Components/ui/textarea";
import { cn } from "@/lib/utils";
import { gooeyToast as toast } from "@/lib/gooeyToast";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { usePage } from "@inertiajs/react";

// Akun asal dan tujuan transfer internal: hanya akun kas atau bank yang aktif dan
// bukan akun induk (keputusan pemilik produk 13 Desember 2026, T-4). Server
// memeriksa ulang aturan yang sama. Mata uang pembayaran mengikuti akun asal dan
// akun tujuan boleh bermata uang lain (T-4a): saat berbeda, form meminta jumlah
// yang diterima rekening tujuan. Akun tanpa mata uang = mata uang dasar.
const TRANSFER_ACCOUNT_FILTERS = {
  account_type: { in: ["cash", "bank"] },
  is_group: false,
};
const accountCurrency = (account, baseCurrency) =>
  account?.currency_code || baseCurrency;

const hasPartyFields = (record) =>
  Boolean(record?.party_type || record?.partyable || record?.paymentable);

export default function Form() {
  const { data, defaultData, setData } = useFormPage(
    {
      date: new Date(),
    },
    {
      trackDefaultValue: false,
      notUseWhenCreate: true,
    },
  );
  const { t } = useLaravelReactI18n();
  const pageProps = usePage().props;
  const { default_currency_id } = pageProps.preferences;
  const formErrors = useFormPageMeta()?.errors ?? {};
  // Selagi sakelar pelunasan nyala (Finance Fase 4, Task 10): dokumen opsional,
  // kurs dari master, dan alokasi banyak faktur. Selagi mati form tetap seperti
  // semula. Server yang memutuskan; ini hanya tampilan.
  const settings = pageProps.paymentSettings ?? {};
  const isSettlement =
    Boolean(settings.allocationEnabled) &&
    ["receive", "pay"].includes(data?.payment_type);
  const isDraft = !defaultData?.submitted_at;
  const isUnlinked = isSettlement && !data?.paymentable;
  const preview = usePaymentPreview(
    isSettlement && isDraft && settings.canPreview
      ? previewPayload(data)
      : null,
  );
  // Isian alokasi dan kurs ketikan tidak berlaku lagi bila konteksnya berubah.
  // Selagi sakelar mati tidak ada yang ditambahkan ke data.
  const resetAllocations = settings.allocationEnabled
    ? { allocations: [] }
    : {};
  const resetRate = settings.allocationEnabled
    ? { exchange_rate: null, exchange_rate_override_reason: null }
    : {};
  // Akun pencatatan ditentukan engine saat posting (Finance Fase 2, Task 12.3,
  // Q-P2-23), jadi form tidak meminta, mengisi default, maupun memuat akun.
  const paymentEntryScheduleColumns = [
    {
      name: "due_date",
      titleTrans: "finances.paymentSchedule.columns.due_date",
      required: true,
      cell({ data, attributes }) {
        return <DatetimePicker type="datetime" value={data} {...attributes} />;
      },
    },
    {
      name: "description",
      titleTrans: "finances.paymentSchedule.columns.description",
      show: false,
      type: "text",
      width: 2,
      cell({ dataRow, data, attributes }) {
        return (
          <Textarea
            disabled={!dataRow?.item}
            rows={1}
            value={data ?? ""}
            {...attributes}
          />
        );
      },
    },
    // Jumlah, dibayar, nota kredit, dan sisa ditampilkan bersama: retur dapat
    // mengisi sebagian jadwal tanpa pembayaran.
    ...[
      "payment_amount",
      "paid_amount",
      "credited_amount",
      "outstanding_amount",
    ].map((name) => ({
      name,
      titleTrans: `finances.paymentSchedule.columns.${name}`,
      required: name === "outstanding_amount",
      readOnly: true,
      width: 1,
      cell({ dataRow, data: value, attributes }) {
        return (
          <NumberInput
            disabled={!dataRow.invoice_portion}
            decimalScale={2}
            currencyCode={data?.currency?.code}
            value={value}
            {...attributes}
          />
        );
      },
    })),
    {
      name: "payment_method",
      titleTrans: "finances.paymentSchedule.columns.payment_method",
      width: 1,
      cell({ data, attributes }) {
        return (
          <PaymentMethodLinkModel
            value={data}
            placeholder={t(
              "finances.paymentTerm.columns.payment_method.placeholder",
            )}
            {...attributes}
          />
        );
      },
    },
    {
      name: "discount_type",
      titleTrans: "finances.paymentSchedule.columns.discount_type",
      width: 1,
      cell({ data, attributes }) {
        return (
          <Select
            value={data}
            {...attributes}
            placeholder={t(
              "finances.paymentSchedule.columns.discount_type.placeholder",
            )}
            optionTrans="finances.paymentSchedule.columns.discount_type.options"
            options={["percentage", "amount"]}
          />
        );
      },
    },
    {
      name: "discount_date",
      titleTrans: "finances.paymentSchedule.columns.discount_date",
      width: 1,
      cell({ data, attributes }) {
        return <DatetimePicker type="datetime" value={data} {...attributes} />;
      },
    },
    {
      name: "discount",
      titleTrans: "finances.paymentSchedule.columns.discount",
      width: 1,
      cell({ data: discount, dataRow, attributes }) {
        return (
          <NumberInput
            value={discount}
            currencyCode={
              dataRow.discount_type == "percentage"
                ? undefined
                : data?.currency?.code
            }
            decimalScale={2}
            suffix={dataRow.discount_type == "percentage" ? "%" : ""}
            min={dataRow.discount_type == "percentage" && 0}
            max={dataRow.discount_type == "percentage" && 100}
            {...attributes}
            className={cn(attributes.className, "text-left")}
          />
        );
      },
    },
  ];
  // Draft lama atau draft lokal bisa memuat transfer internal yang masih berisi
  // pihak/dokumen. Field-nya tersembunyi dan server menolaknya, jadi dibersihkan
  // agar draft itu tetap dapat disimpan.
  const hasTransferLeftover =
    data?.payment_type === "internal_transfer" &&
    !defaultData?.submitted_at &&
    hasPartyFields(data);
  // Draft tersimpan yang berisi sisa langsung berubah saat dibuka, jadi alasannya
  // ditampilkan. Dibaca dari data tersimpan sehingga hilang sesudah disimpan.
  const showTransferLeftoverNotice =
    data?.payment_type === "internal_transfer" &&
    defaultData?.payment_type === "internal_transfer" &&
    !defaultData?.submitted_at &&
    hasPartyFields(defaultData);
  useEffect(() => {
    if (!hasTransferLeftover) return;
    setData((prev) => ({
      ...prev,
      party_type: null,
      partyable: null,
      paymentable: null,
    }));
  }, [hasTransferLeftover, setData]);
  const getAmountPayment = useCallback((paymentSchedules) => {
    let amount = 0;
    paymentSchedules.forEach((paymentSchedule, idx) => {
      if (
        paymentSchedule.outstanding_amount <= 0 ||
        (idx > 0 && new Date() < new Date(paymentSchedule.due_date))
      ) {
        return;
      }

      amount += paymentSchedule.outstanding_amount;
    });
    return amount;
  }, []);
  const selectPayment = useCallback(
    (index) => {
      if (index < 0) return;
      setData((prev) => {
        let amount = 0;
        if (index === 0) {
          amount =
            prev?.paymentable?.payment_schedules[index]?.outstanding_amount;
        } else {
          for (let i = 0; i <= index; i++) {
            amount +=
              prev?.paymentable?.payment_schedules[i]?.outstanding_amount;
          }
        }
        const paymentMethod =
          prev?.paymentable?.payment_schedules[index]?.payment_method;
        return {
          ...prev,
          paid_amount: amount,
          payment_method: paymentMethod,
        };
      });
      toast.success(t("finances.paymentTermTemplate.alert.success"));
    },
    [setData],
  );
  const paymentEntryScheduleActions = useCallback(
    ({ row, index }) => {
      if (defaultData?.submitted_at) return null;
      return (
        <Button
          disabled={row?.outstanding_amount <= 0}
          size="sm"
          className="h-8 mr-4"
          onClick={() => selectPayment(index)}
          type="button"
        >
          {t("finances.paymentSchedule.select")}
        </Button>
      );
    },
    [selectPayment, defaultData?.submitted_at],
  );
  const selectParty = (val) => {
    if (!isUnlinked) {
      setData("partyable", val);
      return;
    }
    setData((prev) => ({ ...prev, partyable: val, ...resetAllocations }));
  };
  const isForeign =
    ["receive", "pay"].includes(data?.payment_type) &&
    Boolean(data?.currency?.code) &&
    data.currency.code !== default_currency_id;
  // Jumlah diterima rekening tujuan (T-4a): hanya bila mata uang rekening tujuan
  // berbeda dari mata uang pembayaran (= mata uang rekening asal).
  const destinationCurrency = accountCurrency(
    data?.account_paid_to,
    default_currency_id,
  );
  const isCrossCurrencyTransfer =
    data?.payment_type === "internal_transfer" &&
    Boolean(data?.account_paid_to) &&
    destinationCurrency !== (data?.currency?.code || default_currency_id);
  useEffect(() => {
    if (isCrossCurrencyTransfer || data?.transfer_received_amount == null)
      return;
    setData((prev) => ({ ...prev, transfer_received_amount: null }));
  }, [isCrossCurrencyTransfer, data?.transfer_received_amount, setData]);
  // Galat kurs tampil di isian kursnya; galat per baris di tabel alokasi.
  const previewErrors = { ...(preview.data?.errors ?? {}) };
  if (isForeign) delete previewErrors.exchange_rate;
  const summaryErrors = splitAllocationErrors(
    previewErrors,
    isUnlinked ? requestLines(data.allocations).map((line) => line.id) : [],
  ).general;
  return (
    <>
      <FormPageContent value="detail">
        <div className="grid md:grid-cols-2  gap-x-3 gap-y-4">
          {showTransferLeftoverNotice && (
            <Alert
              variant="warning"
              appearance="light"
              size="sm"
              className="md:col-span-2"
            >
              <AlertContent>
                <AlertDescription>
                  {t("finances.paymentEntry.transfer_leftover_cleared")}
                </AlertDescription>
              </AlertContent>
            </Alert>
          )}
          <FormInput
            name="date"
            required={true}
            label={t("finances.paymentEntry.columns.date")}
          >
            <DatetimePicker
              type="datetime"
              value={data?.date}
              onValueChange={(val) =>
                setData((prev) => ({
                  ...prev,
                  date: val,
                  // Tanpa override, kurs mengikuti master pada tanggal baru.
                  ...(prev.exchange_rate_override_reason ? {} : resetRate),
                }))
              }
            />
          </FormInput>
          <FormInput
            name="payment_type"
            required={true}
            label={t("finances.paymentEntry.columns.payment_type")}
          >
            <Select
              optionTrans="finances.paymentEntry.columns.payment_type.options"
              options={["receive", "pay", "internal_transfer"]}
              value={data.payment_type}
              onValueChange={(val) => {
                setData((prev) => ({
                  ...prev,
                  payment_type: val,
                  party_type: val
                    ? val === "receive"
                      ? "customer"
                      : val === "pay"
                        ? "supplier"
                        : null
                    : null,
                  // Transfer internal tidak membawa pihak maupun dokumen yang dibayar;
                  // server menolak bila terisi, jadi isian sisa dari jenis sebelumnya dibuang.
                  ...(val === "internal_transfer"
                    ? { partyable: null, paymentable: null }
                    : { account_paid_from: null, account_paid_to: null }),
                  payment_method:
                    prev.payment_type != val ? null : prev.payment_method,
                  ...resetAllocations,
                }));
              }}
            />
          </FormInput>
          {data?.payment_type === "internal_transfer" && (
            <>
              <FormInput
                name="account_paid_from"
                required
                className="col-start-1"
                label={t("finances.paymentEntry.transfer_account_from")}
              >
                <AccountLinkModel
                  value={data.account_paid_from}
                  filters={TRANSFER_ACCOUNT_FILTERS}
                  placeholder={t(
                    "finances.paymentEntry.transfer_account_from_placeholder",
                  )}
                  onValueChange={(val) =>
                    setData((prev) => ({
                      ...prev,
                      account_paid_from: val,
                      // Jumlah diterima milik pasangan akun sebelumnya tidak dibawa.
                      transfer_received_amount: null,
                      // Mata uang pembayaran mengikuti akun asal; kurs dari master.
                      currency: val?.currency_code
                        ? { code: val.currency_code }
                        : null,
                      exchange_rate: null,
                      exchange_rate_override_reason: null,
                    }))
                  }
                />
              </FormInput>
              <FormInput
                name="account_paid_to"
                required
                label={t("finances.paymentEntry.transfer_account_to")}
              >
                <AccountLinkModel
                  value={data.account_paid_to}
                  filters={TRANSFER_ACCOUNT_FILTERS}
                  placeholder={t(
                    "finances.paymentEntry.transfer_account_to_placeholder",
                  )}
                  onValueChange={(val) =>
                    setData((prev) => ({
                      ...prev,
                      account_paid_to: val,
                      // Mata uang tujuan berganti: jumlah diterima lama tidak berlaku.
                      ...(accountCurrency(
                        prev.account_paid_to,
                        default_currency_id,
                      ) !== accountCurrency(val, default_currency_id)
                        ? { transfer_received_amount: null }
                        : {}),
                    }))
                  }
                />
              </FormInput>
            </>
          )}
          {data?.payment_type && data?.payment_type !== "internal_transfer" && (
            <FormInput
              name="payment_method"
              className="col-start-1"
              label={t("finances.paymentEntry.columns.payment_method")}
            >
              <PaymentMethodLinkModel
                value={data.payment_method}
                onValueChange={(val) => {
                  setData((prev) => ({ ...prev, payment_method: val }));
                }}
                placeholder={t(
                  "finances.paymentEntry.columns.payment_method.placeholder",
                )}
              />
            </FormInput>
          )}
        </div>
      </FormPageContent>
      {data?.payment_type && data?.payment_type !== "internal_transfer" && (
        <FormPageContent value="detail">
          <FormPageContentTitle>
            {t(
              "finances.paymentEntry." +
                (data?.payment_type === "receive"
                  ? "payment_from"
                  : "payment_to"),
            )}
          </FormPageContentTitle>
          <div className="grid gap-x-4 gap-y-4 md:grid-cols-2 [&>div]:grid [&>div]:gap-y-4 [&>div]:grid-cols-1 [&>div]:content-start">
            <div>
              <FormInput
                name="party_type"
                required
                label={t("finances.paymentEntry.columns.party_type")}
              >
                <Select
                  placeholder={t(
                    "finances.paymentEntry.columns.party_type.placeholder",
                  )}
                  optionTrans="finances.paymentEntry.columns.party_type.options"
                  options={["customer", "supplier"]}
                  value={data.party_type}
                  onValueChange={(val) => {
                    if (!isUnlinked) {
                      setData("party_type", val);
                      return;
                    }
                    setData((prev) => ({
                      ...prev,
                      party_type: val,
                      partyable: null,
                      ...resetAllocations,
                    }));
                  }}
                />
              </FormInput>
              {data.party_type && (
                <FormInput
                  name="partyable"
                  required={true}
                  disabled={
                    !data.party_type || (!isSettlement && !data.paymentable)
                  }
                  readOnly={!isUnlinked}
                  label={t(
                    "finances.paymentEntry.columns.party_type.options." +
                      data.party_type,
                  )}
                >
                  {data.party_type === "customer" ? (
                    <CustomerLinkModel
                      value={data.partyable}
                      onValueChange={selectParty}
                    />
                  ) : (
                    <SupplierLinkModel
                      value={data.partyable}
                      onValueChange={selectParty}
                    />
                  )}
                </FormInput>
              )}
            </div>
            <div>
              <FormInput
                required={!isSettlement}
                label={t("finances.paymentEntry.columns.paymentable")}
                name="reference_to"
                className="col-start-1"
                error={formErrors.paymentable ?? formErrors["paymentable.id"]}
                description={
                  isSettlement
                    ? t("finances.paymentAllocation.ui.document_optional")
                    : undefined
                }
              >
                <LinkModel
                  disabled={!data.party_type}
                  className="pointer-events-auto"
                  value={data.paymentable}
                  filters={{
                    status: {
                      jsonContains: ["unpaid", "partially_paid", "returned"],
                    },
                    ...((data.party_type === "customer" &&
                      data.payment_type === "receive") ||
                    (data.party_type === "supplier" &&
                      data.payment_type === "pay")
                      ? {
                          return_against_id: null,
                        }
                      : {
                          return_against_id: {
                            not: null,
                          },
                        }),
                  }}
                  model={
                    data.party_type === "customer"
                      ? "App\\Models\\Finances\\SalesInvoice"
                      : data.party_type === "supplier"
                        ? "App\\Models\\Finances\\PurchaseInvoice"
                        : null
                  }
                  // Faktur semua cabang yang dapat dijangkau, sama dengan daftar
                  // alokasi dan jalur simpan (bukan hanya cabang aktif).
                  includeGlobalBranch
                  disabledAddButton={true}
                  fields={[
                    "payment_schedules.due_date",
                    "payment_schedules.payment_amount",
                    "payment_schedules.paid_amount",
                    "payment_schedules.credited_amount",
                    "payment_schedules.outstanding_amount",
                  ]}
                  with={[
                    "currency",
                    "paymentSchedules",
                    "paymentSchedules.paymentMethod",
                    ...(data.party_type === "customer"
                      ? ["customer"]
                      : data.party_type === "supplier"
                        ? ["supplier"]
                        : []),
                  ]}
                  onValueChange={(val) => {
                    setData((prev) => {
                      // Melepas dokumen: pihak dan mata uang dipertahankan untuk
                      // uang muka atau alokasi.
                      if (!val && settings.allocationEnabled) {
                        return { ...prev, paymentable: null };
                      }
                      const paymentSchedules = val?.payment_schedules ?? [];
                      const amount = getAmountPayment(paymentSchedules ?? []);
                      const paymentMethod =
                        paymentSchedules?.[0]?.payment_method;
                      return {
                        ...prev,
                        paymentable: val,
                        currency: val?.currency,
                        // Kosong, bukan 1: angka 1 dianggap kurs ketikan; server mengambil dari tabel kurs.
                        exchange_rate: val?.exchange_rate ?? null,
                        partyable: val?.[prev.party_type] ?? null,
                        paid_amount: amount,
                        payment_method: paymentMethod,
                        ...resetRate,
                        ...resetAllocations,
                      };
                    });
                  }}
                />
              </FormInput>
            </div>
            {data?.paymentable && (
              <div className="col-span-full">
                <FormTable
                  name="paymentEntrySchedules"
                  className="col-start-1 col-span-2"
                  readOnly={true}
                  columns={paymentEntryScheduleColumns}
                  value={data?.paymentable.payment_schedules}
                  actions={paymentEntryScheduleActions}
                />
              </div>
            )}
          </div>
        </FormPageContent>
      )}
      {isUnlinked && (
        <PaymentAllocationSection
          data={data}
          setData={setData}
          settings={settings}
          preview={preview}
          isDraft={isDraft}
        />
      )}
      <FormPageContent title={t("finances.paymentEntry.amount")} value="detail">
        <div className="grid md:grid-cols-2  gap-x-3 gap-y-4">
          {data?.payment_type && data?.payment_type !== "internal_transfer" && (
            <>
              <FormInput
                name="currency"
                readOnly={!isUnlinked}
                disabled={!isSettlement && !data.paymentable}
                label={t("finances.paymentEntry.columns.currency")}
                className="col-start-1"
              >
                <CurrencyLinkModel
                  placeholder={t(
                    "finances.paymentEntry.columns.currency.placeholder",
                  )}
                  value={data.currency}
                  onValueChange={(val) => {
                    if (!isUnlinked) {
                      setData("currency", val);
                      return;
                    }
                    setData((prev) => ({
                      ...prev,
                      currency: val,
                      ...resetRate,
                      ...resetAllocations,
                    }));
                  }}
                />
              </FormInput>
              {!isForeign &&
                isUnlinked &&
                isDraft &&
                (preview.data?.implied_rate?.deviates ||
                  data.exchange_rate_override_reason) && (
                  <div className="space-y-2">
                    {preview.data?.implied_rate?.deviates && (
                      <Alert variant="warning" appearance="light" size="sm">
                        <AlertContent>
                          <AlertDescription>
                            <p>
                              {t(
                                "finances.paymentAllocation.ui.rate.implied_notice",
                                {
                                  percent:
                                    preview.data?.implied_rate?.tolerance ?? "",
                                },
                              )}
                            </p>
                            {!settings.canOverrideRate && (
                              <p>
                                {t(
                                  "finances.paymentAllocation.ui.rate.override_not_allowed",
                                )}
                              </p>
                            )}
                          </AlertDescription>
                        </AlertContent>
                      </Alert>
                    )}
                    {settings.canOverrideRate && (
                      <FormInput
                        name="exchange_rate_override_reason"
                        required
                        label={t(
                          "finances.paymentEntry.columns.exchange_rate_override_reason",
                        )}
                      >
                        <Textarea
                          aria-label={t(
                            "finances.paymentEntry.columns.exchange_rate_override_reason",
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
                )}
              {isForeign && isSettlement && isDraft && (
                <PaymentRateField
                  data={data}
                  setData={setData}
                  rate={preview.data?.rate ?? null}
                  revaluationAsOf={preview.data?.revaluation_as_of ?? null}
                  settings={settings}
                />
              )}
              {isForeign && !(isSettlement && isDraft) && (
                <div className="space-y-2">
                  <FormInput
                    name="exchange_rate"
                    readOnly
                    disabled={!data.paymentable}
                    label={t("finances.paymentEntry.columns.exchange_rate")}
                  >
                    <NumberInput
                      className="text-left"
                      value={data.exchange_rate}
                      onValueChange={(val) => setData("exchange_rate", val)}
                    />
                  </FormInput>
                  <RateTrail
                    rate={data}
                    reason={data.exchange_rate_override_reason}
                  />
                </div>
              )}
            </>
          )}
          <FormInput
            name="paid_amount"
            required={true}
            className="col-start-1"
            label={t("finances.paymentEntry.columns.paid_amount")}
          >
            <NumberInput
              className="text-left"
              decimalScale={2}
              currencyCode={data?.currency?.code}
              value={data.paid_amount}
              onValueChange={(val) => setData("paid_amount", val)}
            />
          </FormInput>
          {isCrossCurrencyTransfer && (
            <FormInput
              name="transfer_received_amount"
              required={true}
              label={t(
                "finances.paymentEntry.columns.transfer_received_amount",
              )}
            >
              <NumberInput
                className="text-left"
                decimalScale={2}
                currencyCode={destinationCurrency}
                value={data.transfer_received_amount}
                onValueChange={(val) =>
                  setData("transfer_received_amount", val)
                }
              />
            </FormInput>
          )}
          {isSettlement && isDraft && settings.canPreview && (
            <div className="md:col-span-2">
              <PaymentSummary
                summary={preview.data?.summary ?? null}
                errors={summaryErrors}
                currency={data.currency?.code ?? default_currency_id}
                baseCurrency={default_currency_id}
                loading={preview.loading}
                failed={preview.failed}
              />
            </div>
          )}
        </div>
      </FormPageContent>
      <FormPageContent
        title={t("finances.paymentEntry.columns.notes")}
        value="detail"
        collapsible
        defaultOpen={data.notes}
      >
        <Textarea
          rows={3}
          value={data.notes ?? ""}
          onChange={(e) => setData("notes", e.target.value)}
        />
      </FormPageContent>
    </>
  );
}
