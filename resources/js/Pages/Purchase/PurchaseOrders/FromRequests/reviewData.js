import { buildDraftData } from "./draftData";

export function buildSubmissionDrafts(state, defaultDate) {
  return state.draftOrder.map((draftId) => {
    const { items, ...header } = buildDraftData(state, draftId, defaultDate);
    return {
      ...header,
      id: draftId,
      items: items.map((item) => ({
        id: item.id,
        source_item_id: item.source_item_id,
        item: item.item,
        unit: item.unit,
        quantity: item.quantity,
        rate: item.rate,
        description: item.description,
        required_date: item.required_date,
        target_warehouse: item.target_warehouse,
        taxes: item.taxes ?? [],
        tax: item.tax,
        tax_rate: item.tax_rate,
      })),
    };
  });
}

// Nilainya kunci terjemahan; tampilkan lewat `draftErrorMessage` (W13-3).
const translationPrefix = "purchase.purchaseOrder.from_requests.";
const errorPrefix = `${translationPrefix}errors.`;

// Pesan server sudah berupa teks, jadi hanya kunci milik kita yang diterjemahkan.
export const draftErrorMessage = (message, t) =>
  [message]
    .flat()
    .map((text) => (String(text).startsWith(errorPrefix) ? t(text) : text))
    .join(", ");

// "items.1.taxes" ditampilkan sebagai "Baris 2, Pajak" (W13-3).
export function draftErrorLabel(path, t) {
  const [field, row, rowField] = path.split(".");
  const name = (key) => t(`${translationPrefix}fields.${key}`);
  return field === "items" && row !== undefined
    ? `${t(`${translationPrefix}row`, { row: Number(row) + 1 })}, ${name(rowField)}`
    : name(field);
}

export function validateSubmissionDrafts(drafts) {
  const errors = {};
  if (!drafts.length) {
    errors.drafts = `${errorPrefix}drafts`;
  }
  drafts.forEach((draft, draftIndex) => {
    const prefix = `drafts.${draftIndex}.`;
    if (!draft.supplier?.id)
      errors[`${prefix}supplier`] = `${errorPrefix}supplier`;
    const date = new Date(draft.date);
    const requiredDate = new Date(draft.required_date);
    if (Number.isNaN(date.getTime()))
      errors[`${prefix}date`] = `${errorPrefix}date`;
    if (Number.isNaN(requiredDate.getTime()) || requiredDate < date) {
      errors[`${prefix}required_date`] = `${errorPrefix}required_date`;
    }
    if (!draft.items?.length) errors[`${prefix}items`] = `${errorPrefix}items`;
    if (draft.discount_on) {
      if (
        !Number.isFinite(Number(draft.discount_rate)) ||
        draft.discount_rate === null ||
        Number(draft.discount_rate) < 0 ||
        Number(draft.discount_rate) > 100
      ) {
        errors[`${prefix}discount_rate`] = `${errorPrefix}discount_rate`;
      }
      if (
        !Number.isFinite(Number(draft.discount_amount)) ||
        draft.discount_amount === null ||
        Number(draft.discount_amount) < 0
      ) {
        errors[`${prefix}discount_amount`] = `${errorPrefix}discount_amount`;
      }
    }
    draft.payment_schedules?.forEach((schedule, scheduleIndex) => {
      const schedulePrefix = `${prefix}payment_schedules.${scheduleIndex}.`;
      if (!schedule.id)
        errors[`${schedulePrefix}id`] = `${errorPrefix}schedule_id`;
      if (Number.isNaN(new Date(schedule.due_date).getTime()))
        errors[`${schedulePrefix}due_date`] = `${errorPrefix}due_date`;
      if (
        !Number.isFinite(Number(schedule.invoice_portion)) ||
        schedule.invoice_portion === null
      )
        errors[`${schedulePrefix}invoice_portion`] =
          `${errorPrefix}invoice_portion`;
      if (
        schedule.discount_type &&
        (schedule.discount === null ||
          !Number.isFinite(Number(schedule.discount)))
      )
        errors[`${schedulePrefix}discount`] = `${errorPrefix}discount`;
      if (
        schedule.discount != null &&
        Number.isNaN(new Date(schedule.discount_date).getTime())
      )
        errors[`${schedulePrefix}discount_date`] =
          `${errorPrefix}discount_date`;
    });
    draft.items?.forEach((item, itemIndex) => {
      const itemPrefix = `${prefix}items.${itemIndex}.`;
      if (!item.source_item_id || !item.item?.id || !item.unit?.id) {
        errors[`${itemPrefix}source_item_id`] = `${errorPrefix}source_item`;
      }
      if (!item.taxes?.length) {
        errors[`${itemPrefix}taxes`] = `${errorPrefix}tax`;
      }
      if (!(Number(item.quantity) >= 1)) {
        errors[`${itemPrefix}quantity`] = `${errorPrefix}quantity`;
      }
      if (!Number.isFinite(Number(item.rate)) || Number(item.rate) < 0) {
        errors[`${itemPrefix}rate`] = `${errorPrefix}rate`;
      }
      if (!item.target_warehouse?.id) {
        errors[`${itemPrefix}target_warehouse`] =
          `${errorPrefix}target_warehouse`;
      }
      const itemDate = new Date(item.required_date);
      if (Number.isNaN(itemDate.getTime()) || itemDate < date) {
        errors[`${itemPrefix}required_date`] = `${errorPrefix}item_date`;
      }
    });
  });
  return errors;
}
