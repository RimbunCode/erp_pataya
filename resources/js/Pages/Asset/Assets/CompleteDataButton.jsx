import { Button } from "@/Components/ui/button";
import usePermission from "@/Hooks/usePermission";
import { useLaravelReactI18n } from "laravel-react-i18n";

/**
 * Tombol "Lengkapi" hanya untuk yang punya izin write Asset (server memeriksa hal yang sama).
 * @param root0
 * @param root0.asset
 * @param root0.onClick
 */
export default function CompleteDataButton({ asset, onClick }) {
  const { t } = useLaravelReactI18n();
  const { can } = usePermission("App\\Models\\Asset\\Asset");

  if (!can("write", { level: 0, user_id: asset.created_by_id })) {
    return null;
  }

  return (
    <Button
      size="sm"
      variant="link"
      className="h-auto p-0 text-xs"
      onClick={onClick}
    >
      {t("asset.asset.complete_now")}
    </Button>
  );
}
