import Handlebars from "handlebars";
import { format as dateFnsFormat } from "date-fns";
import { enUS, id as idLocale } from "date-fns/locale";
import { TZDate } from "@date-fns/tz";
import { formatNumber as formatNumberValue } from "@/Components/NumberInput/formatNumber";
import { convertTemplateLink } from "./linkModelUtils";
import { resolveLabel } from "@/Pages/Core/PrintTemplate/utils/variableTokenUtils";
import {
  buildSignatureHtml,
  EXAMPLE_CREATOR_SIGNATURE,
  EXAMPLE_SIGNATURE,
} from "./signatureSlot";
import { CURRENCY_SYMBOLS } from "./currencySymbols";

// Pemisah angka menurut bahasa templat. Kembaran PHP: `FormatHelperService::usesEnglishSeparators`.
export function separatorsForLocale(lang) {
  return typeof lang === "string" && lang.toLowerCase().startsWith("id")
    ? { groupSeparator: ".", decimalSeparator: "," }
    : { groupSeparator: ",", decimalSeparator: "." };
}

const ID_MONTH_MAP = {
  Januari: "January",
  Februari: "February",
  Maret: "March",
  April: "April",
  Mei: "May",
  Juni: "June",
  Juli: "July",
  Agustus: "August",
  September: "September",
  Oktober: "October",
  November: "November",
  Desember: "December",
  Agu: "Aug",
  Okt: "Oct",
  Des: "Dec",
};

function normalizeNumericInput(value, lang) {
  if (typeof value === "number") {
    return Number.isNaN(value) ? NaN : value;
  }
  if (typeof value !== "string") {
    return NaN;
  }
  let cleaned = value.trim();
  if (cleaned === "") {
    return NaN;
  }
  cleaned = cleaned.replace(/^[^\d\s-]+\s+/u, "");
  // Template berbahasa selain "id": formatData() memakai "," untuk ribuan dan "." untuk desimal, jadi "22,200"
  // tidak boleh dibaca sebagai desimal gaya Indonesia.
  if (
    typeof lang === "string" &&
    !lang.toLowerCase().startsWith("id") &&
    /^-?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?$/.test(cleaned)
  ) {
    return Number(cleaned.replace(/,/g, ""));
  }
  if (
    /^-?\d{1,3}(?:\.\d{3})*,\d+$/.test(cleaned) ||
    /^-?\d+,\d+$/.test(cleaned)
  ) {
    cleaned = cleaned.replace(/\./g, "").replace(",", ".");
    return Number(cleaned);
  }
  if (/^-?\d{1,3}(?:\.\d{3})+$/.test(cleaned)) {
    cleaned = cleaned.replace(/\./g, "");
    return Number(cleaned);
  }
  if (/^-?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/.test(cleaned)) {
    cleaned = cleaned.replace(/,/g, "");
    return Number(cleaned);
  }
  return parseFloat(cleaned);
}

// Nilai dokumen sudah diformat `formatData()` (mis. "2,5", "Rp 10.000"). Kembaran PHP: `ArithmeticHelperService::toFloat`.
function arithmeticValue(value, options) {
  return typeof value === "string"
    ? normalizeNumericInput(value, options?.data?.root?.lang)
    : value;
}

function normalizeDateInput(value) {
  if (typeof value !== "string") {
    return { normalized: value, detectedLocale: null };
  }
  let detectedLocale = null;
  let normalized = value
    .replace(/\b(\d{1,2})(?:st|nd|rd|th)\b/gi, "$1")
    .replace(/\b(?:pukul|at)\s+/gi, "")
    // Locale "id" menulis jam dengan titik ("12.05.03"), yang tidak terbaca
    // `new Date`. Hanya jam setelah tahun 4 digit yang diubah ke titik dua
    // supaya tanggal bertitik seperti "18.10.2026" tidak ikut berubah.
    .replace(
      /(\b\d{4}\s+\d{1,2})\.(\d{2})(?:\.(\d{2}))?\b/,
      (_, head, minute, second) =>
        `${head}:${minute}${second ? `:${second}` : ""}`,
    );

  for (const [idMonth, enMonth] of Object.entries(ID_MONTH_MAP)) {
    const regex = new RegExp(`\\b${idMonth}\\b`, "gi");
    if (regex.test(normalized)) {
      normalized = normalized.replace(regex, enMonth);
      detectedLocale = "id";
    }
  }

  return { normalized, detectedLocale };
}

/**
 * Resolve a dot-notation field path within a DataTableColumns configuration array.
 *
 * Traverses the columns hierarchy following the path segments. For example,
 * given path "customer.name" it will find the "customer" column, then look
 * inside its nested columns for "name".
 * @param {string} path - Dot-notation field path (e.g., "customer.name", "items.product")
 * @param {Array} columns - DataTableColumns configuration array
 * @returns {object|null} The resolved column definition or null if not found
 */
function _resolveFieldPath(path, columns) {
  if (!path || !columns) return null;

  const parts = path.split(".");
  let current = columns;

  for (let i = 0; i < parts.length; i++) {
    const part = parts[i];
    const found = current?.find(
      (col) => col.name === part || col.nameOfFunction === part,
    );

    if (!found) return null;

    // Last segment — return the column definition
    if (i === parts.length - 1) {
      return found;
    }

    // Navigate into nested columns
    if (found.columns && Array.isArray(found.columns)) {
      current = found.columns;
    } else {
      return null;
    }
  }

  return null;
}

export function initHandlebar(trans) {
  Handlebars.registerHelper("relation", function (payload) {
    return convertTemplateLink(payload);
  });

  // ─── Unified Label Helper ───────────────────────────────────────────────────
  // Requirements: 2.9, 2.10, 3.4
  //
  // Retrieves field labels from DataTableColumns configuration.
  // Replaces separate `infoColumns` and `trans` helpers with a unified approach.
  //
  // Usage:
  //   {{label "customer.name"}}
  //   {{label "items.product"}}
  //   {{label "fieldPath" type="preferences"}}
  //   {{label "fieldPath" locale="id"}}
  Handlebars.registerHelper("label", function (path, options) {
    if (typeof path !== "string") return null;

    const root = options.data.root;
    const { columns, modelDoc } = root;

    return resolveLabel(path, columns, modelDoc, trans);
  });

  // ─── Legacy Helpers (kept for backward compatibility) ─────────────────────────
  // These helpers are preserved to avoid breaking existing templates.
  // New templates should use the unified `label` helper instead.

  Handlebars.registerHelper("trans", function (payload) {
    if (typeof payload !== "string") {
      return payload?.title || trans(payload?.titleTrans) || payload?.name;
    } else {
      return trans(payload);
    }
  });
  Handlebars.registerHelper("companyDetail", function (key, options) {
    // Dua pemanggil memakai nama kunci yang berbeda untuk data preference
    // yang sama: PrintPreview.jsx mengirim `company` (sama seperti konteks
    // sisi server), PreviewModal.jsx mengirim `preferences` (dan `company`).
    // Keduanya diterima, kalau tidak halaman cetak melempar sementara
    // pratinjau editor tetap tampil benar.
    const root = options?.data?.root ?? {};
    const data = root.company ?? root.preferences ?? {};
    return data[key] ?? "";
  });
  Handlebars.registerHelper("each", function (context, options) {
    if (!context) return options.fn(context);
    var ret = "";
    for (var i = 0, j = context.length; i < j; i++) {
      context[i].idx = i + 1;
      // `@first`, `@last`, `@index` seperti `each` bawaan; tanpa ini `{{#if @first}}` selalu kosong.
      const data = Handlebars.createFrame(options.data ?? {});
      Object.assign(data, { index: i, first: i === 0, last: i === j - 1 });
      ret = ret + options.fn(context[i], { data });
    }

    return ret;
  });
  Handlebars.registerHelper("infoColumns", function (context, options) {
    if (!context) return options.fn(context);
    const type = options.hash.type ?? "data";
    const oriKey = options.hash.key ?? "";
    const splitKey = oriKey.split(".");

    let data = context?.filter((x) => x.type == type)[0]?.columns;

    for (let key of splitKey) {
      const temp = data?.filter((x) => x.name == key)[0]?.columns;
      if (temp) {
        data = temp;
      }
    }
    data = data?.reduce(
      (a, b) => ({
        ...a,
        [b.name]: options.hash.extract ? b[options.hash.extract] : b,
      }),
      {},
    );
    return options.fn(data);
  });

  // ─── Formatting Helpers ───────────────────────────────────────────────────────
  // Requirements: 2.11, 2.12

  /**
   * Format a date value using a format string.
   * Usage: {{formatDate date "DD/MM/YYYY"}}
   *
   * Supported format tokens (mapped to date-fns):
   *   DD -> dd, MM -> MM, MMM -> MMM, MMMM -> MMMM, YYYY -> yyyy, HH -> HH, mm -> mm, ss -> ss
   */
  Handlebars.registerHelper("formatDate", function (value, formatStr, options) {
    if (value == null || value === "") {
      return "";
    }
    if (typeof formatStr !== "string") {
      return "[formatDate: format parameter must be a string]";
    }

    try {
      // Convert user-friendly format tokens to date-fns tokens
      const dateFnsFormatStr = formatStr
        .replace(/YYYY/g, "yyyy")
        .replace(/DD/g, "dd")
        .replace(/\bss\b/g, "ss");

      const { normalized, detectedLocale } = normalizeDateInput(value);
      const dateValue =
        normalized instanceof Date ? normalized : new TZDate(normalized, "UTC");

      const rootLang = options?.data?.root?.lang ?? detectedLocale;
      const localeObj =
        typeof rootLang === "string" && rootLang.toLowerCase().startsWith("id")
          ? idLocale
          : enUS;

      return dateFnsFormat(dateValue, dateFnsFormatStr, { locale: localeObj });
    } catch (e) {
      return `[formatDate error: ${e.message}]`;
    }
  });

  /**
   * Format a numeric value as currency.
   * Usage: {{formatCurrency amount "IDR"}}
   *
   * Pemisah angkanya mengikuti bahasa templat (tanpa bahasa: gaya Indonesia). Symbol
   * di-resolve dari kode currency via tabel CURRENCY_SYMBOLS (fallback kode).
   */
  Handlebars.registerHelper(
    "formatCurrency",
    function (value, currency, options) {
      if (value == null || value === "") {
        return "";
      }
      if (typeof value !== "number" && typeof value !== "string") {
        return "[formatCurrency: value must be a number or numeric string]";
      }
      if (typeof currency !== "string" || currency.trim() === "") {
        return '[formatCurrency: currency parameter must be a non-empty string (e.g. "IDR", "USD")]';
      }

      try {
        const numericValue = normalizeNumericInput(
          value,
          options?.data?.root?.lang,
        );
        if (Number.isNaN(numericValue)) {
          return "[formatCurrency: value must be a number or numeric string]";
        }
        const code = currency.trim().toUpperCase();
        const symbol = CURRENCY_SYMBOLS[code] ?? code;
        return formatNumberValue(numericValue, {
          ...separatorsForLocale(options?.data?.root?.lang ?? "id"),
          decimalScale: 2,
          prefix: `${symbol} `,
        });
      } catch (e) {
        return `[formatCurrency error: ${e.message}]`;
      }
    },
  );

  /**
   * Format a numeric value with a specified number of decimal places.
   * Usage: {{formatNumber value 2}}
   */
  Handlebars.registerHelper(
    "formatNumber",
    function (value, decimals, options) {
      if (value == null || value === "") {
        return "";
      }
      if (typeof value !== "number" && typeof value !== "string") {
        return "[formatNumber: value must be a number or numeric string]";
      }
      if (typeof decimals !== "number" || !Number.isInteger(decimals)) {
        return "[formatNumber: decimals parameter must be an integer]";
      }

      try {
        const numericValue = normalizeNumericInput(
          value,
          options?.data?.root?.lang,
        );

        if (isNaN(numericValue)) {
          return "[formatNumber: value is not a valid number]";
        }

        return formatNumberValue(numericValue, {
          ...separatorsForLocale(options?.data?.root?.lang ?? "id"),
          decimalScale: decimals,
        });
      } catch (e) {
        return `[formatNumber error: ${e.message}]`;
      }
    },
  );

  /**
   * Convert text to uppercase.
   * Usage: {{uppercase text}}
   */
  Handlebars.registerHelper("uppercase", function (value) {
    if (value == null || value === "") {
      return "";
    }
    if (typeof value !== "string") {
      return "[uppercase: value must be a string]";
    }

    return value.toUpperCase();
  });

  // ─── Arithmetic Helpers for Calculated Columns ────────────────────────────────
  // Requirements: 3.15
  // Support inline expressions in table cells for calculated columns.

  /**
   * Multiply two values.
   * Usage: {{multiply this.quantity this.price}}
   */
  Handlebars.registerHelper("multiply", function (a, b, options) {
    const numA = arithmeticValue(a, options);
    const numB = arithmeticValue(b, options);

    if (numA == null || numB == null || isNaN(numA) || isNaN(numB)) {
      return 0;
    }

    return numA * numB;
  });

  /**
   * Subtract second value from first.
   * Usage: {{subtract this.total this.discount}}
   */
  Handlebars.registerHelper("subtract", function (a, b, options) {
    const numA = arithmeticValue(a, options);
    const numB = arithmeticValue(b, options);

    if (numA == null || isNaN(numA)) return 0;
    if (numB == null || isNaN(numB)) return numA;

    return numA - numB;
  });

  /**
   * Add two values.
   * Usage: {{add this.subtotal this.tax}}
   */
  Handlebars.registerHelper("add", function (a, b, options) {
    const numA = arithmeticValue(a, options);
    const numB = arithmeticValue(b, options);

    if (numA == null || isNaN(numA)) return numB || 0;
    if (numB == null || isNaN(numB)) return numA || 0;

    return numA + numB;
  });

  /**
   * Divide first value by second.
   * Usage: {{divide this.total this.quantity}}
   */
  Handlebars.registerHelper("divide", function (a, b, options) {
    const numA = arithmeticValue(a, options);
    const numB = arithmeticValue(b, options);

    if (numA == null || isNaN(numA)) return 0;
    if (numB == null || numB === 0 || isNaN(numB)) return 0;

    return numA / numB;
  });

  /**
   * Slot tanda tangan penandatangan final.
   *
   * Usage: {{{approvalSignature}}} atau
   *        {{{approvalSignature showName=true showDate=true}}}
   *        {{{approvalSignature role="creator" showName=true}}}
   *
   * TRIPLE-brace wajib, dan helper ini sengaja TIDAK mengembalikan
   * SafeString meskipun bisa. Alasannya paritas: lightncandy di sisi server
   * tidak punya padanan SafeString untuk helper biasa, sehingga di sana
   * double-brace selalu meng-escape markup-nya. Kalau klien memakai
   * SafeString, template ber-double-brace akan tampil benar di pratinjau
   * tetapi keluar sebagai teks `&lt;img ...&gt;` di PDF. Lebih baik kedua
   * sisi menuntut triple-brace dan gagal dengan cara yang sama.
   *
   * TIDAK menerima argumen posisional: yang tercetak selalu penandatangan
   * final, yaitu approver pada step approved dengan sequence terbesar, jadi
   * step tidak bisa dipilih dari template. Argumen posisional pada template
   * lama diabaikan alih-alih menggagalkan render, karena satu helper yang
   * melempar akan mengosongkan SELURUH dokumen.
   */
  Handlebars.registerHelper("approvalSignature", function (...args) {
    const options = args[args.length - 1];
    const root = options?.data?.root ?? {};
    const hash = options?.hash ?? {};

    // role="creator" memilih pembuat dokumen (slot "Dibuat oleh"); nilai
    // lain, termasuk tidak diisi, tetap penandatangan final.
    // Pratinjau dengan data contoh (editor template, belum terikat dokumen)
    // memakai tanda tangan placeholder supaya tata letaknya terlihat.
    const signature =
      hash.role === "creator"
        ? (root.creatorSignature ??
          (root.isExample ? EXAMPLE_CREATOR_SIGNATURE : null))
        : (root.approvalSignature ??
          (root.isExample ? EXAMPLE_SIGNATURE : null));

    return buildSignatureHtml(signature, {
      showName: hash.showName,
      showDate: hash.showDate,
      previewAlt: trans?.("user.signature.preview_alt"),
    });
  });
}
