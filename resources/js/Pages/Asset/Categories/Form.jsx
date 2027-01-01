import { FormPageContent, useFormPage } from "@/Pages/Core/FormPage";

import { FormCheckbox } from "@/Components/ui/checkbox";
import FormInput from "@/Components/FormInput";
import { Input } from "@/Components/ui/input";
import AccountLinkModel from "@/Pages/Finances/Accounts/AccountLinkModel";
import BranchLinkModel from "@/Pages/Settings/Branches/BranchLinkModel";
import FormTable from "@/Components/FormTable";
import React, { useMemo } from "react";
import useBranchFieldAccess from "@/Hooks/useBranchFieldAccess";
import { generateRandom } from "@/lib/utils";
import { useLaravelReactI18n } from "laravel-react-i18n";

const ACCOUNT_COLUMNS = [
  "fixed_asset_account",
  "accumulated_depreciation_account",
  "depreciation_expense_account",
  "capital_work_in_progress_account",
  "gain_loss_disposal_account",
];

export default function Form() {
  const { data, setData, disabled } = useFormPage();
  const { t } = useLaravelReactI18n();
  const { filters: branchFilters } = useBranchFieldAccess();

  const accountColumns = useMemo(
    () => [
      {
        name: "branch",
        titleTrans: "asset.category.accounts.columns.branch",
        required: true,
        unique: true,
        minWidth: 180,
        cell({ data: value, setData, attributes }) {
          return (
            <BranchLinkModel
              value={value}
              onValueChange={(val) => setData("branch", val)}
              {...attributes}
              filters={branchFilters}
            />
          );
        },
      },
      ...ACCOUNT_COLUMNS.map((name) => ({
        name,
        titleTrans: `asset.category.accounts.columns.${name}`,
        show: true,
        minWidth: 180,
        cell({ data: value, setData, attributes }) {
          return (
            <AccountLinkModel
              value={value}
              onValueChange={(val) => setData(name, val)}
              {...attributes}
              filters={{ is_group: false }}
            />
          );
        },
      })),
    ],
    // Hook membuat objek filter baru tiap render; kunci isinya agar kolom tabel tidak dibangun ulang.
    [JSON.stringify(branchFilters)],
  );

  return (
    <>
      <FormPageContent title={null} value="detail">
        <div className="grid grid-cols-1 gap-x-3 gap-y-4">
          <FormInput
            name="category_name"
            required={true}
            label={t("asset.category.columns.category_name")}
          >
            <Input
              value={data?.category_name ?? ""}
              onChange={(e) => setData("category_name", e.target.value)}
            />
          </FormInput>
          <div className="flex flex-col gap-y-2">
            <FormCheckbox
              checked={data?.non_depreciable_category ?? false}
              onCheckedChange={(val) =>
                setData("non_depreciable_category", val)
              }
            >
              {t("asset.category.columns.non_depreciable_category")}
            </FormCheckbox>
          </div>
          <div className="flex flex-col gap-y-2">
            <p className="text-sm font-medium">
              {t("asset.category.accounts.title")}
            </p>
            <FormTable
              name="AssetCategoryAccounts"
              readOnly={disabled}
              columns={accountColumns}
              value={data?.accounts}
              onValueChange={(v) => setData("accounts", v)}
              mapItem={({ item }) => ({
                ...item,
                id: item.id ?? generateRandom(5),
              })}
            />
          </div>
        </div>
      </FormPageContent>
    </>
  );
}
