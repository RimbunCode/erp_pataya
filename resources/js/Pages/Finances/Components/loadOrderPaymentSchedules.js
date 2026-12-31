import axios from "axios";

const FIELDS = [
  "due_date",
  "payment_amount",
  "invoice_portion",
  "description",
  "discount_type",
  "discount",
  "discount_date",
];

/**
 * Termin pesanan untuk disalin ke faktur. `paymentSchedules` pada SO/PO bukan kolom lookup, jadi dibaca lewat lookup
 * `PaymentSchedule` sendiri (izin dan cabang mengikuti dokumen induknya).
 * @param orderId
 */
export default async function loadOrderPaymentSchedules(orderId) {
  const res = await axios.post(route("model"), {
    model: "App\\Models\\Finances\\PaymentSchedule",
    fields: FIELDS,
    filters: { payment_scheduleable_id: orderId },
    order: "due_date:asc",
  });

  return (res.data.data ?? []).map((row) =>
    Object.fromEntries(FIELDS.map((field) => [field, row[field]])),
  );
}
