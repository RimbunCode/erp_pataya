import Form from "./Form";
import LinkModel from "@/Components/LinkModel";
import { forwardRef } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

// Kolom item yang dibaca `paymentTemplateToSchedule()`; lookup membuang kolom yang tidak diminta.
const FIELDS = [
  "items.due_date_based_on",
  "items.credit_period",
  "items.invoice_portion",
  "items.discount_type",
  "items.discount",
  "items.payment_method_id",
];

export default forwardRef(function PaymentTermTemplateLinkModel(
  { value, onValueChange, with: _with = [], placeholder, ...props },
  ref,
) {
  const { t } = useLaravelReactI18n();
  return (
    <LinkModel
      with={["items", "items.paymentMethod", ..._with]}
      fields={FIELDS}
      placeholder={placeholder}
      value={value}
      onValueChange={onValueChange}
      model="App\Models\Finances\PaymentTermTemplate"
      titleDialog={t("finances.paymentTermTemplate.new")}
      classNameDialog="max-w-(--breakpoint-lg)!"
      form={<Form />}
      {...props}
      ref={ref}
    />
  );
});
