import { usePage } from "@inertiajs/react";
import { RiErrorWarningFill } from "@remixicon/react";
import { useLaravelReactI18n } from "laravel-react-i18n";

import {
  Alert,
  AlertContent,
  AlertDescription,
  AlertIcon,
} from "@/Components/ui/alert";

/**
 * Peringatan bila perusahaan belum punya mata uang dasar (`preferences.default_currency_id` kosong). Form dokumen tetap
 * terbuka, tetapi nilai dalam mata uang dasar tidak dapat dihitung sebelum pengaturannya diisi.
 * @returns {import("react").JSX.Element | null}
 */
export default function BaseCurrencyWarning() {
  const { t } = useLaravelReactI18n();
  const baseCurrency = usePage().props.preferences?.default_currency_id;

  if (baseCurrency) {
    return null;
  }

  return (
    <Alert variant="warning" appearance="light" className="mb-4">
      <AlertIcon>
        <RiErrorWarningFill />
      </AlertIcon>
      <AlertContent>
        <AlertDescription>
          {t("core.form.base_currency_missing")}
        </AlertDescription>
      </AlertContent>
    </Alert>
  );
}
