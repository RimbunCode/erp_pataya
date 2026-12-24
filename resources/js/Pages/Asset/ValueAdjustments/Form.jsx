import { FormPageContent, useFormPage } from "@/Pages/Core/FormPage";

import AssetLinkModel from "@/Pages/Asset/Assets/AssetLinkModel";
import DatetimePicker from "@/Components/DatetimePicker";
import FormInput from "@/Components/FormInput";
import NumberInput from "@/Components/NumberInput";
import React, { useEffect } from "react";
import { router, usePage } from "@inertiajs/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

export default function Form() {
  const { data, setData } = useFormPage();
  const { t } = useLaravelReactI18n();
  const { assetBookValue } = usePage().props;
  const assetId = data?.asset?.id;
  // Dokumen tersimpan memakai snapshot-nya; aset yang baru dipilih dihitung server.
  const useSnapshot = !assetId || assetId === data?.asset_id;

  useEffect(() => {
    if (useSnapshot) return;
    router.reload({
      only: ["assetBookValue"],
      data: { book_value_asset: assetId },
      preserveUrl: true,
    });
  }, [assetId, useSnapshot]);

  const currentValue = useSnapshot
    ? data?.current_asset_value
    : assetBookValue?.id === assetId
      ? assetBookValue.value
      : 0;
  // Akun selisih ditentukan engine saat posting (Finance Fase 2, Task 12.3,
  // Q-P2-23), jadi form tidak meminta akun.

  return (
    <FormPageContent title={t("asset.valueAdjustment.title")} value="main">
      <div className="grid gap-x-4 gap-y-4 md:grid-cols-2">
        <FormInput
          name="asset"
          required={true}
          label={t("asset.valueAdjustment.columns.asset_id")}
        >
          <AssetLinkModel
            value={data?.asset}
            onValueChange={(val) => setData("asset", val)}
          />
        </FormInput>
        <FormInput
          name="date"
          required={true}
          label={t("asset.valueAdjustment.columns.date")}
        >
          <DatetimePicker
            type="date"
            value={data?.date}
            onValueChange={(val) => setData("date", val)}
          />
        </FormInput>
        <FormInput
          name="current_asset_value"
          label={t("asset.valueAdjustment.columns.current_asset_value")}
        >
          <NumberInput
            value={currentValue ?? 0}
            decimalScale={2}
            disabled
            className="text-left"
          />
        </FormInput>
        <FormInput
          name="new_asset_value"
          required={true}
          label={t("asset.valueAdjustment.columns.new_asset_value")}
        >
          <NumberInput
            value={data?.new_asset_value ?? 0}
            decimalScale={2}
            onValueChange={(val) => setData("new_asset_value", val)}
            className="text-left"
          />
        </FormInput>
      </div>
    </FormPageContent>
  );
}
