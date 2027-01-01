import { useCallback, useEffect, useRef, useState } from "react";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { gooeyToast as toast } from "@/lib/gooeyToast";

/**
 * Pengganti gelembung bawaan browser (V-15): form memakai `noValidate`, lalu pesan terlokalkan tampil di bawah field.
 * @param validity
 */
const messageKey = (validity) => {
  if (validity.valueMissing) return "required";
  if (validity.typeMismatch) return "format";
  if (validity.rangeUnderflow) return "min";
  if (validity.rangeOverflow) return "max";
  return "invalid";
};

const reveal = (element) => {
  if (!element) return;
  element.scrollIntoView?.({ block: "center", behavior: "smooth" });
  const control = element.matches("input,select,textarea,button")
    ? element
    : element.querySelector("input:not([type=hidden]),select,textarea,button");
  control?.focus({ preventScroll: true });
};

/**
 * Untuk wrapper field (FormInput, sel FormTable): sebarkan `fieldProps` ke elemen pembungkus dan tampilkan `message`.
 * @param name
 * @param label
 */
export function useFieldValidity(name, label) {
  const { t } = useLaravelReactI18n();
  const [message, setMessage] = useState(null);
  const control = useRef(null);

  const onInvalid = useCallback(
    (e) => {
      e.stopPropagation();
      const { validity, min, max } = e.target;
      control.current = e.target;
      // Save berikutnya menghapus pesan lama; `checkValidity` hanya memberi tahu kontrol yang masih tidak sah.
      e.target.addEventListener("field:recheck", () => setMessage(null), {
        once: true,
      });
      setMessage(
        // <select>/<textarea> tidak punya `min`/`max`; pengganti `undefined` membuat `t()` melempar.
        t(`core.form.validation.${messageKey(validity)}`, {
          min: min ?? "",
          max: max ?? "",
        }),
      );
    },
    [t],
  );

  // Pesan hilang begitu nilai kontrol sah (juga untuk Select/LinkModel yang tidak memicu event input).
  // Ditunda satu tick: Select, LinkModel, dan DatetimePicker baru mengisi teks input di effect miliknya sendiri.
  useEffect(() => {
    if (!message) return;
    const timer = setTimeout(() => {
      if (control.current?.validity.valid) setMessage(null);
    }, 0);
    return () => clearTimeout(timer);
  });

  const onInput = useCallback((e) => {
    if (e.target.validity?.valid) setMessage(null);
  }, []);

  // Galat server untuk sel tabel (`items.0.quantity`) dikirim `useRevealFirstError` lewat event DOM.
  const serverRef = useCallback(
    (element) => {
      if (!element) return;
      const show = (e) => {
        // Kontrol lama dari galat klien tidak boleh menghapus pesan server.
        control.current = null;
        setMessage(
          e.detail
            ? e.detail.message
                .replace(e.detail.key, label ?? name)
                // Laravel mengganti `_` dengan spasi pada nama atribut di pesan.
                .replace(e.detail.key.replaceAll("_", " "), label ?? name)
            : null,
        );
      };
      element.addEventListener("field:error", show);
      return () => element.removeEventListener("field:error", show);
    },
    [label, name],
  );

  return {
    message,
    serverRef,
    fieldProps: { onInvalid, onInput, "data-field": name },
  };
}

/**
 * @param form
 * @param t
 * @returns {boolean} false bila ada field yang tidak sah; field pertama digulir dan difokuskan.
 */
export function validateForm(form, t) {
  if (!form) return true;
  Array.from(form.elements).forEach((element) =>
    element.dispatchEvent(new Event("field:recheck")),
  );
  if (form.checkValidity()) return true;
  const first = Array.from(form.elements).find(
    (element) => element.willValidate && !element.validity.valid,
  );
  reveal(first);
  toast.error(t("core.form.validation.summary"));
  return false;
}

/**
 * Elemen field untuk key galat server (`name` atau `items.0.quantity`).
 * @param container
 * @param key
 */
const findField = (container, key) => {
  const [root, index, column] = key.split(".");
  const byName = (name) =>
    Array.from(container.querySelectorAll("[data-field]")).filter(
      (element) => element.dataset.field === name,
    );
  if (column !== undefined && /^\d+$/.test(index)) {
    // `data-row` hanya ada pada sel tabel, jadi field header yang senama tidak ikut terpilih.
    // `data-root` dipasang bila dua tabel satu form punya kolom senama.
    const cell = byName(column).find(
      (element) =>
        element.dataset.row === index &&
        (element.dataset.root ?? root) === root,
    );
    if (cell) return cell;
  }
  return byName(key)[0] ?? byName(root)[0];
};

/**
 * Sesudah galat server: buka tab yang memuat field galat pertama, lalu gulir dan fokus ke sana. Tab yang tidak aktif tidak
 * di-mount, jadi tab dicoba satu per satu; bila tidak ketemu, kembali ke tab semula.
 * @param root0
 * @param root0.errors
 * @param root0.menus
 * @param root0.selected
 * @param root0.select
 */
export function useRevealFirstError({ errors, menus, selected, select }) {
  const containerRef = useRef(null);
  const search = useRef(null);
  const [step, setStep] = useState(0);

  useEffect(() => {
    containerRef.current
      ?.querySelectorAll("[data-field]")
      .forEach((element) =>
        element.dispatchEvent(new CustomEvent("field:error", { detail: null })),
      );
    const key = Object.keys(errors ?? {})[0];
    search.current = key ? { key, origin: null, tried: new Set() } : null;
    if (key) setStep((value) => value + 1);
  }, [errors]);

  useEffect(() => {
    if (!search.current) return;
    // Tunggu collapsible yang baru dibuka selesai di-mount.
    const timer = setTimeout(() => {
      const state = search.current;
      const container = containerRef.current;
      if (!state || !container) return;
      const field = findField(container, state.key);
      if (field && !field.closest('[role="tabpanel"][data-state="inactive"]')) {
        search.current = null;
        Object.entries(errors).forEach(([key, message]) => {
          if (!/^\w+\.\d+\.\w+(\.|$)/.test(key)) return;
          findField(container, key)?.dispatchEvent(
            new CustomEvent("field:error", { detail: { key, message } }),
          );
        });
        reveal(field);
        return;
      }
      const current = selected ?? menus[0]?.value;
      state.origin ??= current;
      state.tried.add(current);
      const next = menus.find((menu) => !state.tried.has(menu.value));
      if (next) {
        select(next.value);
      } else {
        search.current = null;
        select(state.origin);
      }
    }, 0);
    return () => clearTimeout(timer);
  }, [step, selected, menus, select, errors]);

  return containerRef;
}
