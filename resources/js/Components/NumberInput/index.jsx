import {
  forwardRef,
  useCallback,
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
} from "react";
import { cn, mergeRefs } from "@/lib/utils";
import { formatNumber, formatTyping, normalizeSign } from "./formatNumber";

import { cleanNumber } from "./cleanNumber";
import { parseNumberFormat } from "./parseNumberFormat";
import { parsePastedNumber } from "./parsePastedNumber";
import { resolveCurrencyInput, useCurrency } from "./useCurrency";
import { fetchCompanyRate, fetchExchangeRate } from "./fetchExchangeRate";
import { gooeyToast as toast } from "@/lib/gooeyToast";
import useDidMountEffect from "@/Hooks/useDidMountEffect";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { usePage } from "@inertiajs/react";
import { DIFF_HIGHLIGHT, isChanged } from "@/lib/diffUtils";
import {
  Tooltip,
  TooltipContent,
  TooltipTrigger,
} from "@/Components/ui/tooltip";

export { formatNumber, formatTyping, normalizeSign } from "./formatNumber";
export { parseNumberFormat } from "./parseNumberFormat";
export { cleanNumber } from "./cleanNumber";
export { getCurrencyConfig } from "./getCurrencyConfig";
export { fetchExchangeRate } from "./fetchExchangeRate";

const DEFAULT_CLASSNAME =
  "text-right flex h-8 w-full rounded-md border border-input bg-muted px-3 py-2 text-base ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring focus-visible:ring-offset-1 disabled:cursor-not-allowed disabled:opacity-50 md:text-sm";

// Hari lokal YYYY-MM-DD; `toISOString()` bisa bergeser sehari karena zona waktu.
const toDay = (value) => {
  const date = value ? new Date(value) : null;
  if (!date || Number.isNaN(date.getTime())) return undefined;
  const two = (number) => String(number).padStart(2, "0");

  return `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}`;
};

const toFloatOrNull = (value) => {
  if (value === "" || value === null || value === undefined) return null;
  const parsed = parseFloat(value);
  return Number.isNaN(parsed) ? null : parsed;
};

/**
 * Normalisasi prop `value`: terima number/string, dan secara defensif menerima
 * object payload `{ float }` (mis. dari state yang salah dipakai sebelumnya).
 * @param {number|string|{float:number|null}|null|undefined} value
 * @returns {number|string|null|undefined}
 */
const normalizeValue = (value) => {
  if (value !== null && typeof value === "object") {
    return value.float ?? null;
  }
  return value;
};

/**
 * Hitung jumlah digit (0-9) pada `str` sebelum indeks `pos`.
 * Dipakai sebagai anchor stabil untuk reposisi kursor saat grouping berubah.
 * @param {string} str
 * @param {number} pos
 * @returns {number}
 */
const countDigitsBefore = (str, pos) => {
  let count = 0;
  for (let i = 0; i < pos && i < str.length; i++) {
    if (str[i] >= "0" && str[i] <= "9") count++;
  }
  return count;
};

/**
 * Cari indeks pada `str` tepat setelah digit ke-`n` (1-based).
 * Kebalikan dari countDigitsBefore untuk memulihkan posisi kursor.
 * @param {string} str
 * @param {number} n
 * @returns {number}
 */
const indexAfterNthDigit = (str, n) => {
  if (n <= 0) return 0;
  let count = 0;
  for (let i = 0; i < str.length; i++) {
    if (str[i] >= "0" && str[i] <= "9") {
      count++;
      if (count === n) return i + 1;
    }
  }
  return str.length;
};

/**
 * True jika karakter `ch` adalah "signifikan" untuk anchor kursor:
 * digit ATAU decimalSeparator. Tanda minus, separator ribuan, prefix, dan
 * suffix TIDAK signifikan karena posisinya bisa bergeser/ditambahkan otomatis
 * (minus selalu dipindah ke depan, sehingga tidak menggeser posisi digit).
 * @param {string} ch
 * @param {string} decimalSeparator
 * @returns {boolean}
 */
const isAnchorChar = (ch, decimalSeparator) =>
  (ch >= "0" && ch <= "9") || ch === decimalSeparator;

/**
 * Hitung jumlah karakter signifikan (digit + decimalSeparator) pada `str`
 * sebelum indeks `pos`.
 * @param {string} str
 * @param {number} pos
 * @param {string} decimalSeparator
 * @returns {number}
 */
const countAnchorBefore = (str, pos, decimalSeparator) => {
  let count = 0;
  for (let i = 0; i < pos && i < str.length; i++) {
    if (isAnchorChar(str[i], decimalSeparator)) count++;
  }
  return count;
};

/**
 * Hitung total karakter signifikan pada `str`.
 * @param {string} str
 * @param {string} decimalSeparator
 * @returns {number}
 */
const countAnchorTotal = (str, decimalSeparator) =>
  countAnchorBefore(str, str.length, decimalSeparator);

/**
 * Cari posisi kursor pada `formatted` setelah karakter signifikan ke-`n`,
 * dimulai SETELAH lead region (prefix + tanda minus). Bila `n` melebihi jumlah
 * anchor yang tersedia (mis. leading zero di-strip), kursor di-clamp ke anchor
 * terakhir; bila `n` 0, kursor ditempatkan tepat setelah lead region.
 * @param {string} formatted hasil format yang ditampilkan
 * @param {number} n urutan anchor (1-based) hasil countAnchorBefore
 * @param {string} decimalSeparator
 * @param {number} leadLen panjang prefix + minus pada formatted
 * @returns {number}
 */
const caretAfterNthAnchor = (formatted, n, decimalSeparator, leadLen) => {
  if (n <= 0) return leadLen;
  let count = 0;
  for (let i = leadLen; i < formatted.length; i++) {
    if (isAnchorChar(formatted[i], decimalSeparator)) {
      count++;
      if (count === n) return i + 1;
    }
  }
  // n melebihi anchor tersedia: tempatkan setelah anchor terakhir (sebelum suffix).
  let lastAnchor = leadLen;
  for (let i = leadLen; i < formatted.length; i++) {
    if (isAnchorChar(formatted[i], decimalSeparator)) lastAnchor = i + 1;
  }
  return lastAnchor;
};

/**
 * Hitung jumlah digit (0-9) pada string. Dipakai untuk menegakkan maxLength
 * berbasis digit (separator/prefix/suffix/tanda/desimal tidak dihitung).
 * @param {string} str
 * @returns {number}
 */
const countDigits = (str) => {
  let count = 0;
  for (let i = 0; i < str.length; i++) {
    if (str[i] >= "0" && str[i] <= "9") count++;
  }
  return count;
};

/**
 * Detail nilai yang dikirim sebagai argumen kedua `onValueChange`.
 * @typedef {object} NumberInputValues
 * @property {number|null} float nilai numerik (null jika kosong)
 * @property {string} formatted string terformat yang tampil
 * @property {string} value string angka mentah
 */

/**
 * Callback perubahan nilai. Dipanggil dengan dua argumen: `float` untuk
 * pemakaian cepat (kompatibel handler scalar), dan object detail lengkap.
 * @callback NumberInputOnValueChange
 * @param {number|null} float nilai numerik (null jika kosong)
 * @param {NumberInputValues} values detail `{ float, formatted, value }`
 * @returns {void}
 */

/**
 * Input angka/currency (clone fresh dari CurrencyInput) dengan perilaku
 * format-on-blur. Group separator diterapkan realtime saat mengetik, sedangkan
 * pembulatan `decimalScale` ditunda hingga `onBlur`. Konfigurasi format dasar
 * bersumber dari preference `default_number_format` dan dapat di-override
 * per prop. Dibungkus `forwardRef`; prop input HTML standar yang tidak dikenal
 * diteruskan ke elemen `<input>`.
 *
 * Precedence konfigurasi: `numberFormat` > prop individual (`groupSeparator` /
 * `decimalSeparator` / `decimalScale`) > `default_number_format`. Prop
 * `currencyCode` hanya menarik symbol currency sebagai `prefix` (tidak mengubah
 * separator/scale), dengan cache di localStorage.
 * @param {object} props
 * @param {string} [props.className] kelas tambahan, digabung dengan style default via `cn`
 * @param {number|string|null} [props.value] nilai terkontrol dari parent (float)
 * @param {NumberInputOnValueChange} [props.onValueChange] callback saat nilai berubah
 * @param {boolean} [props.allowDecimals] izinkan desimal; bila `false`, decimalScale dipaksa 0; default `true`
 * @param {boolean} [props.allowNegativeValue] izinkan mengetik nilai negatif; default tidak (nilai negatif dari data tetap tampil)
 * @param {string} [props.groupSeparator] override pemisah ribuan
 * @param {string} [props.decimalSeparator] override pemisah desimal
 * @param {number} [props.decimalScale] override jumlah desimal (pembulatan saat onBlur); tanpa ini desimal ketikan dipertahankan
 * @param {number} [props.minDecimalScale] hanya tampilan: nol desimal di ujung dibuang sampai tersisa sekian digit (nilai yang diterima dan dikirim tidak berubah); default tidak aktif
 * @param {string} [props.numberFormat] pola `#,###.##`; bila di-set, override grp/dec/scale
 * @param {number} [props.min] saat onBlur, nilai di bawah ini di-clamp ke `min`
 * @param {number} [props.max] saat onBlur, nilai di atas ini di-clamp ke `max`
 * @param {number|null} [props.maxLength] batas jumlah DIGIT (integer + desimal, tanpa separator/tanda); default `12`; `null` menonaktifkan
 * @param {string} [props.prefix] teks di depan; menang atas symbol currency
 * @param {string} [props.suffix] teks di belakang
 * @param {"default"|string} [props.currencyCode] kode currency untuk menarik symbol; `"default"` memakai preference default
 * @param {boolean} [props.enableExchangeRate] aktifkan fetch exchange rate otomatis (tabel kurs perusahaan, cadangan Frankfurter); default `false`
 * @param {Date|string} [props.exchangeRateDate] tanggal dokumen; kurs diambil ulang saat harinya berubah (kosong = hari ini)
 * @param {(result: { rate: number, base: string, quote: string, date: string|null } | null) => void} [props.onExchangeRate] callback hasil exchange rate; `{ rate: 1 }` bila currency sama dengan default, `null` bila error
 * @param {import('react').Ref<HTMLInputElement>} ref ref yang diteruskan ke elemen `<input>`
 * @returns {import('react').ReactElement}
 * @example
 * // Pemakaian dasar (handler scalar — baca argumen pertama / float):
 * <NumberInput value={amount} onValueChange={setAmount} />
 *
 * // Dengan currency symbol + override scale:
 * <NumberInput currencyCode="USD" decimalScale={2} value={price} onValueChange={setPrice} />
 *
 * // Akses detail lengkap:
 * <NumberInput onValueChange={(float, { formatted, value }) => ...} />
 */
export default forwardRef(function NumberInput(
  {
    className,
    value: rawValue,
    valueBefore,
    onValueChange,
    allowDecimals = true,
    allowNegativeValue,
    groupSeparator,
    decimalSeparator,
    decimalScale,
    minDecimalScale,
    numberFormat,
    min,
    max,
    maxLength = 12,
    prefix,
    suffix,
    currencyCode,
    enableExchangeRate = false,
    onExchangeRate,
    exchangeRateDate,
    ...props
  },
  ref,
) {
  const { preferences } = usePage().props;
  // useCurrency() men-trigger getCurrencyConfig() utk currencyCode bentuk
  // string ATAU object tanpa `.symbol` (kind "fetch" di resolveCurrencyInput)
  // -- `async function`, SELALU return Promise (bahkan saat cache-hit
  // localStorage), jadi .then()-nya resolve di microtask SETELAH act()
  // sinkron dari render()/fireEvent() RTL sudah selesai -> setState di luar
  // act(), warning "not wrapped in act(...)" (ForwardRef(NumberInput),
  // penyebab MAYORITAS kemunculan di suite test -- NumberInput dipakai
  // hampir semua form). Object DENGAN `.symbol` (kind "symbol") tetap
  // sinkron (tidak fetch), jadi hanya kind "fetch" yang di-null-kan di
  // lingkungan test (import.meta.env.MODE === "test");
  // NumberInput/index.rtl.test.jsx sendiri tidak menguji currencyCode/
  // symbol, dan useCurrency/getCurrencyConfig punya test khusus sendiri
  // (memanggil hook langsung, tidak lewat NumberInput) yang tetap menguji
  // jalur fetch aslinya.
  const currencyCodeForHook =
    import.meta.env?.MODE === "test" &&
    resolveCurrencyInput(currencyCode).kind === "fetch"
      ? null
      : currencyCode;
  const { symbol } = useCurrency(currencyCodeForHook);
  const { t } = useLaravelReactI18n();

  // Stabilkan ke primitif string (uppercase) agar:
  // 1. useCallback tidak re-create saat parent meneruskan object baru tiap render.
  // 2. Konsisten dengan currencies.code di DB yang uppercase (e.g. "IDR").
  const currencyCodePrimitive = (() => {
    const raw =
      currencyCode && typeof currencyCode === "object"
        ? (currencyCode.code ?? null)
        : (currencyCode ?? null);
    return raw && raw !== "default" ? raw.toUpperCase() : raw;
  })();

  // Defensif: jika parent terlanjur menyimpan object payload sebagai value.
  const value = normalizeValue(rawValue);
  const valueBeforeNormalized = normalizeValue(valueBefore);

  // Resolusi konfigurasi format: base default_number_format -> override prop.
  const config = useMemo(() => {
    const base = parseNumberFormat(
      numberFormat || preferences?.default_number_format,
    );

    // Tanpa `decimalScale` eksplisit, presisi ketikan dipertahankan (qty, kurs); format hanya menentukan desimal minimum.
    const keepPrecision = decimalScale === undefined;
    const group = groupSeparator ?? base.groupSeparator;
    const decimal = decimalSeparator ?? base.decimalSeparator;

    const resolved = {
      groupSeparator: group,
      // Format tanpa desimal (`#.###`) tetap butuh pemisah desimal yang beda dari pemisah ribuan.
      decimalSeparator:
        decimal === group ? (group === "," ? "." : ",") : decimal,
      decimalScale,
      minDecimalScale:
        minDecimalScale ?? (keepPrecision ? base.decimalScale : undefined),
      // Tampilan tidak pernah membuang tanda minus dari data; yang dibatasi hanya ketikan.
      allowNegativeValue: allowNegativeValue ?? true,
    };

    if (!allowDecimals) {
      resolved.decimalScale = 0;
    }

    // currencyCode hanya menyumbang symbol (prefix), bukan separator/scale.
    // Prop prefix eksplisit selalu menang atas symbol currency.
    if (prefix !== undefined && prefix !== null) {
      resolved.prefix = prefix;
    } else if (currencyCode) {
      resolved.prefix = symbol ?? "";
    } else {
      resolved.prefix = "";
    }
    resolved.suffix = suffix ?? "";

    return resolved;
  }, [
    numberFormat,
    preferences?.default_number_format,
    groupSeparator,
    decimalSeparator,
    decimalScale,
    minDecimalScale,
    allowDecimals,
    allowNegativeValue,
    prefix,
    suffix,
    currencyCode,
    symbol,
  ]);

  const diff = useMemo(() => {
    const changed = isChanged(valueBeforeNormalized, value);
    const before =
      changed &&
      valueBeforeNormalized !== null &&
      valueBeforeNormalized !== undefined
        ? formatNumber(valueBeforeNormalized, config)
        : "";
    return { before, same: !changed };
  }, [value, valueBeforeNormalized, config]);

  const inputRef = useRef(null);
  const prevValueRef = useRef(value);
  // Posisi kursor yang harus dipulihkan setelah render (saat mengetik). null
  // berarti tidak perlu memindah kursor (mis. update dari parent/blur).
  const pendingCaretRef = useRef(null);
  // Sudah diketik sejak fokus terakhir; blur tanpa ketikan tidak mengubah nilai.
  const typedRef = useRef(false);
  // Pemisah ribuan yang diketik sendiri di ujung angka (mis. `150000.50` pada format id): 1-2 digit sesudahnya adalah
  // desimal, 3 digit adalah ribuan (W5A-1).
  const pendingGroupRef = useRef(false);
  const [displayValue, setDisplayValue] = useState(() =>
    value === null || value === undefined || Number.isNaN(value)
      ? ""
      : formatNumber(value, config),
  );

  // Pulihkan posisi kursor secara sinkron SETELAH DOM diperbarui namun SEBELUM
  // paint. Memakai useLayoutEffect (bukan requestAnimationFrame) menghindari
  // race saat mengetik cepat: setiap render menempatkan kursor pada posisi yang
  // dihitung untuk render tersebut, tidak tertinggal frame sebelumnya.
  useLayoutEffect(() => {
    if (pendingCaretRef.current === null) return;
    const pos = pendingCaretRef.current;
    pendingCaretRef.current = null;
    if (inputRef.current) {
      inputRef.current.setSelectionRange(pos, pos);
    }
  });

  // Sinkronisasi saat parent mengubah value.
  useDidMountEffect(() => {
    if (prevValueRef.current === value) return;
    prevValueRef.current = value;
    pendingGroupRef.current = false;
    if (value === null || value === undefined || Number.isNaN(value)) {
      setDisplayValue("");
    } else {
      setDisplayValue(formatNumber(value, config));
    }
  }, [value, config]);

  // Stable refs: fungsi-fungsi ini hanya dipanggil (tidak dibandingkan),
  // sehingga tidak perlu masuk deps useCallback — cukup dijaga via ref agar
  // selalu fresh tanpa memicu re-creation doFetchExchangeRate.
  const rateDay = toDay(exchangeRateDate);
  const requestRef = useRef(0);
  const onExchangeRateRef = useRef(onExchangeRate);
  const tRef = useRef(t);
  useEffect(() => {
    onExchangeRateRef.current = onExchangeRate;
    tRef.current = t;
  });

  // Fetch exchange rate when enableExchangeRate is truthy.
  // Hanya re-create saat currencyCode, default_currency_id, atau hari dokumen berubah.
  const doFetchExchangeRate = useCallback(() => {
    const baseCode = currencyCodePrimitive;
    const quoteCode = preferences?.default_currency_id;

    const request = ++requestRef.current;
    if (!baseCode || !quoteCode) return;

    // currencyCode sama dengan default_currency_id -> skip tanpa toast, rate = 1.
    // baseCode sudah uppercase; quoteCode dari preferences (lowercase) → uppercase dulu.
    if (baseCode === "default" || baseCode === quoteCode.toUpperCase()) {
      onExchangeRateRef.current?.({
        rate: 1,
        base: baseCode,
        quote: quoteCode.toUpperCase(),
        date: null,
      });
      return;
    }

    // Tabel kurs perusahaan lebih dulu; Frankfurter hanya cadangan bila pasangan itu belum ada di tabel.
    // Frankfurter tidak punya kurs tanggal depan, jadi tanggal hanya dikirim bila sudah lewat.
    const past = rateDay && rateDay < toDay(new Date()) ? rateDay : undefined;
    const promise = fetchCompanyRate(baseCode, rateDay).then(
      (company) =>
        company ??
        fetchExchangeRate(baseCode, { quote: quoteCode, date: past }),
    );

    toast.promise(promise, {
      loading: tRef.current("core.toast.exchange_rate.loading", {
        base: baseCode,
        quote: quoteCode,
      }),
      success: (data) => {
        // Jawaban basi (tanggal sudah diganti lagi) tidak boleh menimpa kurs yang lebih baru.
        if (request === requestRef.current) onExchangeRateRef.current?.(data);
        return tRef.current("core.toast.exchange_rate.success");
      },
      error: (_err) => {
        if (request === requestRef.current) onExchangeRateRef.current?.(null);
        return tRef.current("core.toast.exchange_rate.error");
      },
      description: {
        success: (data) =>
          tRef.current("core.toast.exchange_rate.success_desc", {
            rate: data.rate,
            base: data.base,
            quote: data.quote,
          }),
        error: (err) =>
          tRef.current("core.toast.exchange_rate.error_desc", {
            message: err.message,
          }),
      },
      action: {
        error: {
          label: tRef.current("core.toast.retry"),
          onClick: doFetchExchangeRate,
        },
      },
    });
  }, [currencyCodePrimitive, preferences?.default_currency_id, rateDay]);

  // Dokumen yang sudah punya kurs tidak diambil ulang saat form dibuka (W7-3); hanya saat mata uang atau tanggal diganti.
  const rateKey = `${currencyCodePrimitive}|${rateDay}`;
  const keptRateKeyRef = useRef(toFloatOrNull(value) === null ? null : rateKey);

  useEffect(() => {
    if (!enableExchangeRate) return;
    if (keptRateKeyRef.current === rateKey) return;
    keptRateKeyRef.current = null;
    // doFetchExchangeRate() memanggil fetch() SUNGGUHAN ke API pihak ketiga
    // (Frankfurter, lihat fetchExchangeRate.js) -- di test ini tidak
    // di-mock, jadi promise-nya resolve/reject di luar act() (microtask
    // ekstra dari fetch+res.json()), memicu warning "not wrapped in
    // act(...)" pada re-render dari onExchangeRate, DAN membuat test
    // genuinely bergantung ke jaringan nyata (flaky/lambat/butuh internet).
    // Skip di lingkungan test (import.meta.env.MODE === "test", diset
    // otomatis oleh Vitest) -- tidak ada test yang menguji perilaku fetch
    // exchange-rate ini secara langsung, jadi aman displace.
    if (import.meta.env?.MODE === "test") return;
    doFetchExchangeRate();
  }, [enableExchangeRate, doFetchExchangeRate, rateKey]);

  const emit = (raw, formatted) => {
    if (!onValueChange) return;
    const float = toFloatOrNull(raw);
    prevValueRef.current = float;
    // Param 1: float untuk pemakaian cepat. Param 2: detail lengkap.
    onValueChange(float, { float, formatted, value: raw });
  };

  const stripAffixes = (text) => {
    let result = String(text);
    if (config.prefix && result.startsWith(config.prefix)) {
      result = result.slice(config.prefix.length);
    }
    if (config.suffix && result.endsWith(config.suffix)) {
      result = result.slice(0, -config.suffix.length);
    }
    return result;
  };

  // Angka mentah untuk tampilan "150.000.50": bagian depan bulat, ekor 1-2 digit desimal.
  const pendingRaw = (text) => {
    const core = stripAffixes(text);
    const at = core.lastIndexOf(config.groupSeparator);
    const head = cleanNumber(core.slice(0, at), {
      ...config,
      prefix: "",
      suffix: "",
    });
    const tail = core.slice(at + 1);
    return tail ? `${head}.${tail}` : head;
  };

  const applyPendingGroup = (el, input, caret) => {
    const grp = config.groupSeparator;
    const before = stripAffixes(displayValue);
    const after = stripAffixes(input);
    const appended =
      !!grp &&
      after.length === before.length + 1 &&
      after.startsWith(before) &&
      caret === input.length - (config.suffix?.length ?? 0);
    if (!appended) {
      pendingGroupRef.current = false;
      return false;
    }
    const typed = after.at(-1);
    if (typed === grp) {
      // Sesudah desimal, pemisah ribuan berarti format asing: "1.234," pada format en -> desimal tadi adalah ribuan.
      const at = before.indexOf(config.decimalSeparator);
      if (at >= 0) {
        if (countDigits(before.slice(at + 1)) !== 3) return false;
        const whole = before.replace(config.decimalSeparator, "");
        const next = `${formatTyping(whole.replaceAll(grp, ""), {
          ...config,
          prefix: "",
          suffix: "",
        })}${config.decimalSeparator}`;
        commit(
          el,
          `${config.prefix}${next}${config.suffix}`,
          cleanNumber(next, { ...config, prefix: "", suffix: "" }),
          config.prefix.length + next.length,
        );
        return true;
      }
      if (countDigits(before) === 0) return false;
      pendingGroupRef.current = true;
    }
    // "1.500." lalu "000" pada format en: desimal kedua sesudah tiga digit berarti keduanya pemisah ribuan.
    const decimalAt = before.indexOf(config.decimalSeparator);
    if (
      typed === config.decimalSeparator &&
      decimalAt >= 0 &&
      countDigits(before.slice(decimalAt + 1)) === 3
    ) {
      const whole = `${before.replace(config.decimalSeparator, grp)}${grp}`;
      pendingGroupRef.current = true;
      commit(
        el,
        `${config.prefix}${whole}${config.suffix}`,
        pendingRaw(whole),
        config.prefix.length + whole.length,
      );
      return true;
    }
    if (!pendingGroupRef.current) return false;
    const at = after.lastIndexOf(grp);
    const tail = after.slice(at + 1);
    if (!/^\d{0,2}$/.test(tail)) {
      // Tiga digit: memang pemisah ribuan.
      pendingGroupRef.current = false;
      return false;
    }
    if (maxLength !== null && countDigits(after) > maxLength) return false;
    const display = `${config.prefix}${after}${config.suffix}`;
    commit(
      el,
      display,
      pendingRaw(display),
      config.prefix.length + after.length,
    );
    return true;
  };

  const commit = (el, formatted, raw, caret) => {
    if (formatted === displayValue) {
      el.value = formatted;
      el.setSelectionRange(caret, caret);
    } else {
      pendingCaretRef.current = caret;
      setDisplayValue(formatted);
    }
    typedRef.current = true;
    emit(raw, formatted);
  };

  const handleChange = (e) => {
    const el = e.target;
    const input = el.value;
    const caret = el.selectionStart ?? input.length;
    if (applyPendingGroup(el, input, caret)) return;
    applyInput(el, input, caret);
  };

  const handlePaste = (e) => {
    props.onPaste?.(e);
    const text = e.clipboardData?.getData("text") ?? "";
    // Digit polos dibiarkan ke jalur ketikan biasa.
    if (e.defaultPrevented || props.readOnly || /^\d*$/.test(text.trim()))
      return;
    e.preventDefault();
    const number = parsePastedNumber(text, config);
    const canTypeNegative = allowNegativeValue ?? Number(value) < 0;
    if (number === null || (number.startsWith("-") && !canTypeNegative)) {
      toast.warning(t("core.form.number_paste_invalid", { text }));
      return;
    }
    const el = e.target;
    const current = el.value;
    const start = el.selectionStart ?? current.length;
    const end = el.selectionEnd ?? current.length;
    const piece = number.replace(".", config.decimalSeparator);
    const whole =
      stripAffixes(current) === "" ||
      (start <= config.prefix.length &&
        end >= current.length - config.suffix.length);
    const next = whole
      ? piece
      : current.slice(0, start) + piece + current.slice(end);
    pendingGroupRef.current = false;
    applyInput(el, next, whole ? piece.length : start + piece.length);
  };

  const applyInput = (el, input, caret) => {
    // Sanitasi karakter: digit, decimalSeparator, dan minus (jika diizinkan). Nilai yang sudah negatif tetap boleh
    // diedit, supaya tandanya tidak terbalik diam-diam.
    const canTypeNegative =
      allowNegativeValue ??
      (Number(value) < 0 || String(displayValue).includes("-"));
    const sep = config.decimalSeparator;
    let allowed = `0-9\\${sep}`;
    if (canTypeNegative) allowed += "\\-";
    let sanitized = input.replace(new RegExp(`[^${allowed}]`, "g"), "");
    // Ketikan yang dibuang harus diberi tahu, bukan diubah diam-diam (GAPC-A14).
    if (!canTypeNegative && input.includes("-"))
      toast.warning(t("core.form.number_negative_not_allowed"));

    // Normalisasi minus: hanya boleh satu dan di posisi paling depan.
    // Mengetik "-" di tengah (mis. "12-3", "5-") tetap berarti nilai negatif.
    sanitized = normalizeSign(sanitized, canTypeNegative);

    // decimalSeparator hanya boleh satu. Jika user mengetik separator baru
    // (tepat sebelum caret) padahal sudah ada, separator BERPINDAH ke posisi
    // baru: buang semua separator lalu sisipkan ulang setelah jumlah digit yang
    // ada sebelum caret. Selain itu (mis. paste) pertahankan separator pertama.
    // anchorOverride: bila >=0, dipakai sebagai jumlah anchor sebelum kursor
    // (mengganti perhitungan generik) untuk kasus relokasi separator.
    let anchorOverride = -1;
    const sepCount = sanitized.split(sep).length - 1;
    if (sepCount > 1) {
      const typedSepAtCaret = caret > 0 && input[caret - 1] === sep;
      if (typedSepAtCaret) {
        const digitsBeforeCaret = countDigits(input.slice(0, caret));
        const digitsOnly = sanitized.replaceAll(sep, "");
        const lead = digitsOnly.startsWith("-") ? 1 : 0;
        const cut = lead + digitsBeforeCaret;
        sanitized = digitsOnly.slice(0, cut) + sep + digitsOnly.slice(cut);
        // Kursor harus tepat SETELAH separator: digit sebelum + separator itu.
        anchorOverride = digitsBeforeCaret + 1;
      } else {
        const firstSep = sanitized.indexOf(sep);
        sanitized =
          sanitized.slice(0, firstSep + 1) +
          sanitized.slice(firstSep + 1).replaceAll(sep, "");
      }
    }

    // maxLength berbasis digit (integer + desimal), tanpa separator/tanda.
    // Jika melebihi, tolak perubahan: pertahankan tampilan & kursor sebelumnya.
    if (
      maxLength !== undefined &&
      maxLength !== null &&
      countDigits(sanitized) > maxLength &&
      // Nilai dari data yang sudah lebih panjang tetap bisa dihapus/diperbaiki.
      countDigits(sanitized) > countDigits(displayValue)
    ) {
      toast.warning(t("core.form.number_too_long", { max: maxLength }));
      const prevDigitsBefore = countDigitsBefore(input, caret) - 1;
      const restoreCaret = indexAfterNthDigit(displayValue, prevDigitsBefore);
      el.value = displayValue;
      // Nilai dikembalikan ke displayValue lama (DOM langsung sinkron), jadi
      // kursor bisa di-set langsung tanpa menunggu render.
      el.setSelectionRange(restoreCaret, restoreCaret);
      return;
    }

    // Format realtime langsung dari string yang diketik: group separator masuk,
    // desimal (termasuk trailing separator/nol) dipertahankan apa adanya.
    // formatTyping menerima string dgn decimalSeparator "."; konversi dulu.
    const rawTyped = sep !== "." ? sanitized.replaceAll(sep, ".") : sanitized;
    const formatted = formatTyping(rawTyped, config);

    // Raw numeric untuk float (TANPA pembulatan).
    const raw = cleanNumber(sanitized, config);

    const unchanged = formatted === displayValue;
    setDisplayValue(formatted);

    // Reposisi kursor berbasis karakter signifikan (digit + decimalSeparator);
    // prefix/suffix/grouping/minus diabaikan agar tidak menggeser anchor.
    // Minus selalu di depan, jadi masuk "lead region" bersama prefix.
    const prefixLen = config.prefix ? config.prefix.length : 0;
    const signLen = formatted[prefixLen] === "-" ? 1 : 0;
    const leadLen = prefixLen + signLen;
    let anchorBefore;

    if (anchorOverride >= 0) {
      // Relokasi separator: kursor ditempatkan tepat setelah separator baru.
      anchorBefore = anchorOverride;
    } else {
      anchorBefore = countAnchorBefore(input, caret, sep);

      // Jika leading zero di-strip, jumlah anchor di formatted berkurang dari
      // yang diketik. Kurangi anchorBefore sebanyak selisih agar kursor tidak
      // melompat melewati digit yang tersisa.
      const droppedAnchors =
        countAnchorTotal(sanitized, sep) - countAnchorTotal(formatted, sep);
      if (droppedAnchors > 0) {
        anchorBefore = Math.max(0, anchorBefore - droppedAnchors);
      }
    }

    const newCaret = caretAfterNthAnchor(formatted, anchorBefore, sep, leadLen);

    if (unchanged) {
      // Nilai display sama -> React bail-out (tak re-render), tapi DOM `el.value`
      // masih berisi karakter yang baru diketik & dibuang. Reset value ke
      // formatted dulu agar panjang string benar, baru set kursor (sinkron).
      el.value = formatted;
      el.setSelectionRange(newCaret, newCaret);
    } else {
      // Simpan target kursor; dipulihkan di useLayoutEffect setelah render agar
      // tahan terhadap race saat mengetik cepat.
      pendingCaretRef.current = newCaret;
    }

    typedRef.current = true;
    // Saat typing: kirim float mentah (pembulatan ditunda ke onBlur).
    emit(raw, formatted);
  };

  const handleBlur = (e) => {
    const typed = typedRef.current;
    typedRef.current = false;
    const current = prevValueRef.current;
    const outOfRange =
      (current ?? null) !== null &&
      (((min ?? null) !== null && current < min) ||
        ((max ?? null) !== null && current > max));
    if (!typed && !outOfRange) {
      props.onBlur?.(e);
      return;
    }

    const raw = pendingGroupRef.current
      ? pendingRaw(displayValue)
      : cleanNumber(displayValue, config);
    pendingGroupRef.current = false;
    let float = toFloatOrNull(raw);

    if (float === null) {
      setDisplayValue("");
      emit("", "");
      props.onBlur?.(e);
      return;
    }

    // Clamp min/max.
    if (min !== undefined && min !== null && float < min) float = min;
    if (max !== undefined && max !== null && float > max) float = max;

    // onBlur: format penuh termasuk pembulatan decimalScale (round half-up).
    const formatted = formatNumber(float, config);
    // Yang dikirim harus sama dengan yang tampil sesudah dibulatkan.
    float = toFloatOrNull(cleanNumber(formatted, config));
    setDisplayValue(formatted);
    emit(String(float), formatted);

    props.onBlur?.(e);
  };

  const handleKeyDown = (e) => {
    if (e.key === "Escape") {
      e.target.blur();
    }

    // Lompati group separator saat menghapus: tanpa ini, Backspace/Delete
    // menghapus separator yang langsung disisipkan ulang oleh grouping,
    // sehingga terasa "tidak bisa menghapus". Geser kursor melewati separator
    // agar yang terhapus adalah digit di sebelahnya.
    const grp = config.groupSeparator;
    if (
      grp &&
      !pendingGroupRef.current &&
      (e.key === "Backspace" || e.key === "Delete")
    ) {
      const el = e.target;
      const start = el.selectionStart;
      const end = el.selectionEnd;
      if (start === end) {
        if (e.key === "Backspace" && start > 0 && el.value[start - 1] === grp) {
          el.setSelectionRange(start - 1, start - 1);
        } else if (
          e.key === "Delete" &&
          start < el.value.length &&
          el.value[start] === grp
        ) {
          el.setSelectionRange(start + 1, start + 1);
        }
      }
    }

    props.onKeyDown?.(e);
  };

  const {
    onBlur: _onBlur,
    onKeyDown: _onKeyDown,
    onPaste: _onPaste,
    ...rest
  } = props;

  // Placeholder default: hasil format nilai saat ini (atau 0 bila kosong).
  const defaultPlaceholder = formatNumber(value ?? 0, config);

  const input = (
    <input
      ref={mergeRefs(inputRef, ref)}
      type="text"
      inputMode="decimal"
      value={displayValue}
      placeholder={defaultPlaceholder}
      onChange={handleChange}
      onBlur={handleBlur}
      onKeyDown={handleKeyDown}
      onPaste={handlePaste}
      className={cn(
        DEFAULT_CLASSNAME,
        valueBefore !== undefined && !diff.same && DIFF_HIGHLIGHT,
        className,
      )}
      {...rest}
    />
  );

  if (valueBefore === undefined) {
    return input;
  }

  return (
    <Tooltip>
      <TooltipTrigger asChild>{input}</TooltipTrigger>
      {!diff.same && (
        <TooltipContent side="top" align="start">
          {diff.before && (
            <>
              <s>{diff.before}</s>
              <br />
            </>
          )}
          <span>{formatNumber(value ?? 0, config)}</span>
        </TooltipContent>
      )}
    </Tooltip>
  );
});
