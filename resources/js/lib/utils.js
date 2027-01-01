import { Children, cloneElement } from "react";
import { differenceInCalendarDays, format } from "date-fns";
import { enUS, id as idLocale } from "date-fns/locale";
import {
  every,
  isArray,
  isEmpty,
  isNull,
  isPlainObject,
  isUndefined,
} from "lodash";

import { Buffer } from "buffer";
import axios from "axios";
import { clsx } from "clsx";
import { gooeyToast } from "@/lib/gooeyToast";
import { twMerge } from "tailwind-merge";

export function cn(...inputs) {
  return twMerge(clsx(inputs));
}

// Meta appends dari LinkModel::getAppends() (route, canDelete, keyModel,
// canCancel, appendStatus, thisModel, templateLink, disabledOn) — dikirim backend
// sebagai bagian dataTableColumns untuk keperluan dependsOn/query resolution,
// TAPI bukan kolom data asli sehingga tak boleh muncul di UI picker/filter.
export const META_APPEND_COLUMN_NAMES = [
  "route",
  "canDelete",
  "canCancel",
  "canUpdate",
  "keyModel",
  "appendStatus",
  "thisModel",
  "templateLink",
  "disabledOn",
];

export function isMetaAppendColumn(column) {
  return META_APPEND_COLUMN_NAMES.includes(column?.name);
}
export function getRandomInt(max) {
  return Math.floor(Math.random() * max);
}
export function formatBytes(bytes, decimals = 2) {
  if (bytes === 0) return "0 Bytes";

  const k = 1024;
  const sizes = ["B", "KB", "MB", "GB", "TB", "PB", "EB", "ZB", "YB"];
  const i = Math.floor(Math.log(bytes) / Math.log(k));

  return (
    parseFloat((bytes / Math.pow(k, i)).toFixed(decimals)) + " " + sizes[i]
  );
}

// Kolom bertipe "image" bisa berisi file-ID lokal (files.preview) ATAU URL
// langsung (mis. avatar OAuth provider) — dua sumber berbeda diserialize ke
// satu field sama (lihat User::getPictureAttribute()). isImageUrl membedakan
// keduanya; protocol-relative (//host/x.jpg) ikut dihitung URL karena avatar
// provider (Google dkk) kadang mengirim tanpa skema eksplisit.
export const isImageUrl = (value) => /^(https?:)?\/\//.test(value ?? "");

// src Avatar final dari kolom "image": URL langsung dipakai apa adanya (+
// cache-bust ?v=), file-ID diarahkan ke route files.preview (+ cache-bust).
// Cache-bust pakai value itu sendiri (bukan updated_at model): field seperti
// picture bisa berasal dari relasi lain (mis. UserProvider.avatar_url) yang
// updated_at-nya tak tercermin di updated_at model utama — value langsung
// berubah persis ketika sumber gambarnya berubah, jadi selalu akurat.
export const resolveImageSrc = (value) => {
  if (!value) return null;
  const base = isImageUrl(value) ? value : window.route("files.preview", value);
  return `${base}?v=${encodeURIComponent(value)}`;
};

export function mergeRefs(...inputRefs) {
  return (ref) => {
    inputRefs.forEach((inputRef) => {
      if (!inputRef) {
        return;
      }

      if (typeof inputRef === "function") {
        inputRef(ref);
      } else {
        inputRef.current = ref;
      }
    });
  };
}
export function generateRandom(length, includeSpecial = false) {
  let result = "";
  let characters =
    "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789";
  if (includeSpecial) {
    characters += "!@#$%^&*()_+-=[]{}|;':\",./<>?";
  }
  const charactersLength = characters.length;
  let counter = 0;
  while (counter < length) {
    result += characters.charAt(Math.floor(Math.random() * charactersLength));
    counter += 1;
  }
  return result;
}

export function isNullOrWhitespace(input) {
  if (typeof input === "undefined" || input == null) return true;

  return input.replace(/\s/g, "").length < 1;
}

export const SingleChildContainer = ({ children, ...props }) => {
  return cloneElement(Children.only(children), {
    ...props,
  });
};
export function toSnakeCase(text) {
  return text
    .replace(/\s+/g, "_") // ubah spasi jadi underscore
    .replace(/([a-z])([A-Z])/g, "$1_$2") // pisahkan camelCase -> camel_Case
    .replace(/-+/g, "_") // ubah dash jadi underscore
    .toLowerCase(); // semuanya jadi lowercase
}

export function cleanedQuillOutput(str) {
  const route = window.route;
  str = str.replace(/href="(?!https?:\/\/)([^"]*)"/g, 'href="https://$1"');
  str = str.replace(
    /<span([^>]*)data-id="([^"]+)"([^>]*)data-value="([^"]+)"([^>]*)>.*?<\/span>/g,
    `<a$1 data-id="$2"$3 data-value="$4"$5 href="${route("users.index")}/$2" target="_blank" rel="noreferrer">@\$4</a>`,
  );
  const list = str.split("<p>");

  let startIndex = 0;
  let endIndex = 0;
  for (let i = 0; i < list.length; i++) {
    startIndex = i;
    let str = list[i].replace("</p>", "").trimStart();
    if (isNullOrWhitespace(str) || str == "<br>") continue;
    break;
  }
  for (let i = list.length - 1; i >= 0; i--) {
    endIndex = i;
    let str = list[i].replace("</p>", "").trimStart();
    if (isNullOrWhitespace(str) || str == "<br>") continue;
    break;
  }

  return list
    .slice(startIndex, endIndex + 1)
    .map((item, index) => {
      const newStr = item.replace("</p>", "");
      if (index == 0) {
        return "<pre>" + newStr.trimStart() + "</pre>";
      }
      return "<pre>" + newStr + "</pre>";
    })
    .join("");
}
export function getCookieByName(name) {
  const cookies = document.cookie.split(";");
  for (let cookie of cookies) {
    cookie = cookie.trim();
    if (cookie.startsWith(name + "=")) {
      return cookie.substring(name.length + 1);
    }
  }
  return null;
}
export function removeCookie(name, path) {
  setCookie(name, "", {
    days: -1,
    path: path,
  });
}
export function setCookie(name, value, { days = 1, path = "/", sameSite }) {
  let expires = "";
  if (days) {
    const date = new Date();
    date.setTime(date.getTime() + days * 24 * 60 * 60 * 1000);
    expires = "; expires=" + date.toUTCString();
  }
  let cookie = `${name}=${value}${expires}; path=${path}`;
  if (sameSite) {
    cookie += `; SameSite=${sameSite}`;
  }

  document.cookie = cookie;
}
export const saveToLocalStorage = (key, data, expiredDays) => {
  const jsonString = JSON.stringify(data);
  const base64 = Buffer.from(jsonString).toString("base64");
  localStorage.setItem(
    key,
    JSON.stringify({
      // pathname: window.location.pathname,
      expiredDate: expiredDays
        ? new Date(Date.now() + expiredDays * 24 * 60 * 60 * 1000).toISOString()
        : null,
      updatedAt: new Date().toISOString(),
      data: base64,
    }),
  );
};
export const getFromLocalStorage = (key) => {
  // key = `${window.location.pathname}/${key}`;
  let dataCookie = localStorage.getItem(key);
  if (dataCookie != null) {
    if (typeof dataCookie === "string") {
      try {
        dataCookie = JSON.parse(dataCookie);
      } catch (e) {
        console.error("Error parsing cookie data:", e);
        return;
      }
    }
    // if (dataCookie.pathname !== window.location.pathname) {
    //   // console.log("Cookie data does not match current path, ignoring.");
    //   return;
    // }
    if (
      dataCookie.expiredDate &&
      new Date(dataCookie.expiredDate) < new Date(Date.now())
    ) {
      localStorage.removeItem(key);
      // removeCookie(key, window.location.pathname);
      return;
    }
    const jsonString = Buffer.from(dataCookie.data, "base64").toString();
    return JSON.parse(jsonString);
  }
  return null;
};
export const removeFromLocalStorage = (key) => {
  // key = `${window.location.pathname}/${key}`;
  localStorage.removeItem(key);
};
export const checkFileType = (patternType, fileType) => {
  const patern = "^"
    .concat(patternType)
    .replaceAll("/**", "/.*")
    .replaceAll("/*/", "/[^/]*/")
    .replaceAll("/*", "/.*")
    .replaceAll("/", "\\/?")
    .concat("$");

  const rgx = new RegExp(patern, "g");
  return rgx.test(fileType);
};

export function getLocaleDate(locale) {
  switch (locale) {
    case "id":
      return idLocale;
    default:
      return enUS;
  }
}

/**
 * Tanggal `YYYY-MM-DD` dari server menjadi teks sesuai bahasa; nilai lain dikembalikan apa adanya.
 * @param {string|null|undefined} value
 * @param {string} locale
 * @param {string} [pattern]
 * @returns {string|null|undefined}
 */
export function formatIsoDate(value, locale, pattern = "PP") {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value ?? "")) return value;
  const date = new Date(`${value}T00:00:00`);
  return Number.isNaN(date.getTime())
    ? value
    : format(date, pattern, {
        locale: getLocaleDate(locale),
      });
}

/**
 * Tanggal `YYYY-MM-DD` atau `YYYY-MM-DD HH:mm(:ss)` dari server (sudah di zona perusahaan)
 * menjadi teks sesuai bahasa tanpa menggeser zona waktu.
 * @param {string|null|undefined} value
 * @param {string} locale
 * @param {string} [pattern]
 * @returns {string|null|undefined}
 */
export function formatIsoDateTime(value, locale, pattern = "PPp") {
  if (/^\d{4}-\d{2}-\d{2}$/.test(value ?? "")) {
    return formatIsoDate(value, locale);
  }
  if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/.test(value ?? "")) {
    const date = new Date(value.replace(" ", "T"));
    return Number.isNaN(date.getTime())
      ? value
      : format(date, pattern, { locale: getLocaleDate(locale) });
  }
  return value;
}

/**
 * Ganti setiap tanggal ISO `YYYY-MM-DD` dalam teks (mis. tajuk kolom atau catatan server)
 * menjadi format sesuai bahasa tanpa mengubah nilai yang dikirim ke server atau ekspor.
 * @param {string|null|undefined} text
 * @param {string} locale
 * @returns {string|null|undefined}
 */
export function replaceIsoDates(text, locale) {
  if (typeof text !== "string") return text;
  return text.replace(/\b\d{4}-\d{2}-\d{2}\b/g, (match) =>
    formatIsoDate(match, locale),
  );
}

// Timestamp ISO ke tanggal (dan jam) menurut zona browser pengguna.
export function formatDateTime(value, locale, pattern = "PPp") {
  const date = new Date(value ?? "");
  return Number.isNaN(date.getTime())
    ? ""
    : format(date, pattern, { locale: getLocaleDate(locale) });
}

export function getValueObject(obj, key) {
  const keys = key.split(".");
  // `templateLink` menulis nama relasi (`approvalInstance`), JSON Eloquent mengirimnya snake_case.
  const newValue = keys.reduce(
    (x, y) => x?.[y] ?? x?.[y.replace(/[A-Z]/g, (c) => `_${c.toLowerCase()}`)],
    obj,
  );
  return newValue;
}

export function isValidStatus(status) {
  return !inArray(status, [
    "draft",
    "canceled",
    "rejected",
    "deleted",
    "closed",
    "need_approval",
    "inactive",
  ]);
}

export function camelize(str) {
  return str
    .replace(/(?:^\w|[A-Z]|\b\w)/g, function (word, index) {
      return index === 0 ? word.toLowerCase() : word.toUpperCase();
    })
    .replace(/\s+/g, "");
}

export function isDeepEmpty(value) {
  if (isUndefined(value)) return true;
  if (isNull(value)) return true;

  // Cek array
  if (isArray(value)) {
    return value.length === 0 || every(value, isDeepEmpty);
  }

  // Cek object
  if (isPlainObject(value)) {
    return isEmpty(value) || every(value, (v) => isDeepEmpty(v));
  }

  // Selain itu dianggap "ada nilai"
  return false;
}

export function inArray(haystack, needles) {
  // haystack boleh berupa array ATAU value tunggal (mis. inArray(status, "draft")
  // dan inArray(["a","b"], value) sama-sama dipakai di codebase). Value tunggal
  // dibungkus jadi array 1 elemen agar tidak ter-iterasi per-karakter (kasus string).
  const haystackList = Array.isArray(haystack) ? haystack : [haystack];

  let found = false;
  for (let i in haystackList) {
    if (Array.isArray(needles)) {
      for (let j in needles) {
        if (haystackList[i] == needles[j]) {
          found = true;
          break;
        }
      }
      if (found) break;
      continue;
    }
    if (haystackList[i] == needles) {
      found = true;
      break;
    }
  }

  return found;
}

export const calculateArray = (arr, keyColumn, operator) => {
  if (!(keyColumn && operator)) return 0;
  const length = arr?.length ?? 0;
  let operatorIn = operator;
  if (operator === "average") operatorIn = "+";
  const result = arr
    ? arr?.reduce((a, b) => {
        if (typeof a === "object") a = a[keyColumn] ?? 0;
        b = b[keyColumn] ?? 0;
        switch (operatorIn) {
          case "+":
            return a + b;
          case "-":
            return a - b;
          case "*":
            return a * b;
          case "/":
            return a / b;
          case "%":
            return a % b;
          case "^":
            return a ** b;
          case "&&":
            return a && b;
          case "||":
            return a || b;
          default:
            return 0;
        }
      }, 0)
    : 0;
  if (operator === "average") return length != 0 ? result / length : 0;
  return result;
};

// Port dari App\Services\Sales\RentalDurationService::diffInDaysInclusive() (PHP) --
// kedua ujung tanggal dihitung penuh (inklusif), sesuai requirements rental-actual-duration.
export const calculateDurationDays = (startDate, endDate) => {
  return differenceInCalendarDays(new Date(endDate), new Date(startDate)) + 1;
};

// Port dari App\Services\Sales\RentalDurationService::calculateAmount() (PHP) --
// wajib disinkronkan manual jika formula PHP berubah, lihat design.md rental-actual-duration
// bagian "Konsistensi PHP<->JS".
export const calculateRentalAmount = (monthlyRate, durationDays) => {
  if (durationDays <= 30) {
    return (monthlyRate / 30) * durationDays;
  }

  const fullMonths = Math.floor(durationDays / 30);
  const remainingDays = durationDays % 30;

  return fullMonths * monthlyRate + remainingDays * (monthlyRate / 30);
};

export const DEFAULT_PRINT_FONTS = Object.freeze([
  "Times New Roman",
  "Arial",
  "Helvetica",
  "Segoe UI",
  "Verdana",
  "Tahoma",
  "Trebuchet MS",
  "Georgia",
  "Garamond",
  "Cambria",
  "Courier New",
  "Roboto",
  "Noto Sans",
  "Noto Serif",
]);

const normalizeFontName = (font) => {
  if (typeof font !== "string") {
    return "";
  }
  return font.trim();
};

const dedupeFonts = (fonts = []) => {
  const map = new Map();
  fonts.forEach((font) => {
    const normalized = normalizeFontName(font);
    if (!normalized) {
      return;
    }
    const key = normalized.toLowerCase();
    if (!map.has(key)) {
      map.set(key, normalized);
    }
  });
  return Array.from(map.values());
};

const inferGenericFontFamily = (fontFamily = "") => {
  const value = fontFamily.toLowerCase();
  if (/mono|courier|consolas|menlo|code|terminal|source code/.test(value)) {
    return "monospace";
  }
  if (
    /serif|times|georgia|garamond|cambria|palatino|book antiqua/.test(value)
  ) {
    return "serif";
  }
  return "sans-serif";
};

export const getSafePrintFontFamily = (fontFamily, genericFamily) => {
  const normalized = normalizeFontName(fontFamily);
  const fallback = genericFamily ?? inferGenericFontFamily(normalized);
  if (!normalized) {
    return fallback;
  }

  const escaped = normalized.replace(/\\/g, "\\\\").replace(/'/g, "\\'");
  return `'${escaped}', ${fallback}`;
};

export const getFonts = async () => {
  const fallbackFonts = [...DEFAULT_PRINT_FONTS];
  if (
    typeof window === "undefined" ||
    typeof window.queryLocalFonts !== "function"
  ) {
    return fallbackFonts;
  }

  try {
    const availableFonts = await window.queryLocalFonts();
    const localFonts = dedupeFonts(
      Array.from(availableFonts).map((font) => font?.family ?? ""),
    );
    const fallbackSet = new Set(
      fallbackFonts.map((font) => font.toLowerCase()),
    );
    const additionalFonts = localFonts
      .filter((font) => !fallbackSet.has(font.toLowerCase()))
      .sort((a, b) => a.localeCompare(b));

    return [...fallbackFonts, ...additionalFonts];
  } catch (err) {
    console.error(err.name, err.message);
    return fallbackFonts;
  }
};

/**
 * Mengambil data model melalui route "model".
 * @param {string} model
 * @param {Record<string, unknown>} filters
 * @typedef {object} DataModelOptions
 * @property {number=} limit jika 1 maka hanya mengembalikan satu item
 * @param {DataModelOptions & Record<string, unknown>} [options] opsi tambahan (default `{}`)
 * @param {string} [errorMessage] pesan toast saat gagal (terjemahkan di pemanggil)
 * @returns {Promise<Record<string, unknown> | Array<Record<string, unknown>>>}
 */
export const getDataModel = async (
  model,
  filters,
  options = {},
  errorMessage = "Gagal memuat data. Silakan coba lagi.",
) => {
  try {
    const result = await axios.post(window.route("model"), {
      model,
      filters,
      ...options,
    });
    const data = result?.data?.data;
    return options.limit == 1 ? data[0] : data;
  } catch (error) {
    gooeyToast.error(errorMessage);
    throw error;
  }
};
/**
 * Mengecek izin aksi pada model di level tertentu.
 * @param {Record<string, Record<number, Array<{ only_creator: boolean, permissions: Record<string, boolean> }>>>} permissions
 * @param {string} model
 * @param {string} action
 * @param {number} [level] level akses (default 0)
 * @param {string[]} [ignorePermissionModels] daftar FQCN model yang bypass gate permission
 * @returns {{ allowed: boolean, onlyCreator: boolean }}
 */
export function checkPermission(
  permissions,
  model,
  action,
  level = 0,
  ignorePermissionModels = [],
) {
  if (ignorePermissionModels.includes(model)) {
    return { allowed: true, onlyCreator: false };
  }

  const modelPermissions = permissions[model];
  const levelPermissions = modelPermissions ? modelPermissions[level] : null;
  if (!levelPermissions) return { allowed: false, onlyCreator: false };

  // Izin paling longgar menang: onlyCreator hanya true bila SEMUA entri yang
  // memberi aksi bersifat only_creator (sama dengan DataTable::_checkPermission).
  let allowed = false;
  let onlyCreator = true;
  for (let levelPermission of Object.values(levelPermissions) ?? []) {
    if (!levelPermission.permissions[action]) continue;
    allowed = true;
    if (!levelPermission.only_creator) onlyCreator = false;
  }

  return { allowed, onlyCreator: allowed ? onlyCreator : false };
}
