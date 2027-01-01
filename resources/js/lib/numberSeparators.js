// Pemisah angka menurut bahasa templat. Kembaran PHP: `FormatHelperService::usesEnglishSeparators`.
export function separatorsForLocale(lang) {
  return typeof lang === "string" && lang.toLowerCase().startsWith("id")
    ? { groupSeparator: ".", decimalSeparator: "," }
    : { groupSeparator: ",", decimalSeparator: "." };
}
