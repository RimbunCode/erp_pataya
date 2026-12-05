import { router } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import FormInput from "@/Components/FormInput";
import InputError from "@/Components/InputError";
import Select from "@/Components/Select";
import { Button } from "@/Components/ui/button";
import { Label } from "@/Components/ui/label";
import usePermission from "@/Hooks/usePermission";
import { useFormPage } from "@/Pages/Core/FormPage";

const OPTIONS = [
  "operating",
  "investing",
  "financing",
  "cash",
  "non_cash_adjustment",
  "none",
];

// Hanya disarankan, tidak pernah diisi otomatis (D-20).
const SUGGESTED_CASH_TYPES = ["cash", "bank"];

const OPTION_TRANS = "finances.account.columns.cash_flow_category.options";

function Hint({ accountType, value, onUse }) {
  const { t } = useLaravelReactI18n();
  const suggested = !value && SUGGESTED_CASH_TYPES.includes(accountType);

  return (
    <div className="mt-0.5 flex flex-col items-start gap-1 text-sm text-muted-foreground">
      <p>{t("finances.account.cash_flow.hint")}</p>
      {suggested && (
        <>
          <p>{t("finances.account.cash_flow.suggestion")}</p>
          {onUse && (
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => onUse("cash")}
            >
              {t("finances.account.cash_flow.use_suggestion")}
            </Button>
          )}
        </>
      )}
    </div>
  );
}

// Akun yang sudah punya transaksi: form-nya terkunci seluruhnya, jadi kategori disimpan lewat jalurnya sendiri.
function LockedCashFlowCategory({ account }) {
  const { t } = useLaravelReactI18n();
  const { can } = usePermission("App\\Models\\Finances\\Account");
  const saved = account.cash_flow_category ?? "";
  const [value, setValue] = useState(saved);
  const [error, setError] = useState(null);
  const [saving, setSaving] = useState(false);
  const allowed = can("write", { user_id: account.created_by_id, level: 0 });

  useEffect(() => {
    setValue(saved);
    setError(null);
  }, [account.id, saved]);

  function save() {
    setSaving(true);
    setError(null);
    router.put(
      route("accounts.cashFlowCategory", account.id),
      { cash_flow_category: value || null },
      {
        preserveScroll: true,
        onError: (errors) => setError(errors.cash_flow_category ?? null),
        onFinish: () => setSaving(false),
      },
    );
  }

  const label = t("finances.account.columns.cash_flow_category");

  return (
    <div className="grid grid-cols-1 content-start">
      <Label className="mb-2 h-auto truncate">{label}</Label>
      <Select
        aria-label={label}
        placeholder={t(
          "finances.account.columns.cash_flow_category.placeholder",
        )}
        optionTrans={OPTION_TRANS}
        options={OPTIONS}
        value={value}
        readOnly={!allowed}
        onValueChange={(val) => setValue(val ?? "")}
      />
      <Hint
        accountType={account.account_type}
        value={value}
        onUse={allowed ? setValue : null}
      />
      {error && <InputError message={error} className="mt-0.5 text-sm" />}
      {allowed && (
        <Button
          type="button"
          size="sm"
          className="mt-2 justify-self-start"
          disabled={saving || value === saved}
          onClick={save}
        >
          {t("finances.account.cash_flow.save")}
        </Button>
      )}
    </div>
  );
}

// Kategori arus kas pada form Akun (Finance Fase 5, Task 6.1): hanya untuk akun neraca. Akun laba rugi yang terlanjur
// punya nilai tetap menampilkannya supaya dapat dikosongkan.
export default function CashFlowCategoryField() {
  const { t } = useLaravelReactI18n();
  const { data, setData, disabled, defaultData } = useFormPage();
  const locked = Boolean(disabled && defaultData?.id);
  const current = locked ? defaultData : data;

  if (
    current?.report_type !== "balance_sheet" &&
    !current?.cash_flow_category
  ) {
    return null;
  }

  if (locked) {
    return <LockedCashFlowCategory account={defaultData} />;
  }

  return (
    <FormInput
      name="cash_flow_category"
      label={t("finances.account.columns.cash_flow_category")}
      description={
        <Hint
          accountType={data.account_type}
          value={data.cash_flow_category}
          onUse={disabled ? null : (val) => setData("cash_flow_category", val)}
        />
      }
    >
      <Select
        placeholder={t(
          "finances.account.columns.cash_flow_category.placeholder",
        )}
        optionTrans={OPTION_TRANS}
        options={OPTIONS}
        value={data.cash_flow_category ?? ""}
        onValueChange={(val) => setData("cash_flow_category", val || null)}
      />
    </FormInput>
  );
}
