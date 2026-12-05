import { formatNumber } from "@/lib/numberFormat";
import { usePage } from "@inertiajs/react";
import { useCallback } from "react";

// Format tampilan jumlah menurut pola angka perusahaan; hanya untuk dibaca.
export default function useAmountFormat() {
  const numberFormat = usePage().props.preferences?.default_number_format;

  return useCallback(
    (value, currency) => {
      if (value === null || value === undefined || value === "") return "-";
      const text = formatNumber(value, { full: true, numberFormat });

      return currency ? `${currency} ${text}` : text;
    },
    [numberFormat],
  );
}
