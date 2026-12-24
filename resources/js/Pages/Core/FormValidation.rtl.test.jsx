import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { useState } from "react";

// V-15: field wajib kosong diberi pesan terlokalkan di dekat field, bukan gelembung bawaan browser.
const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

let formErrorsOverride = {};
const submitSpy = vi.fn();

function useFormFake(seed) {
  const [data, setDataState] = useState(seed ?? {});
  const setData = (...args) => {
    if (typeof args[0] === "function") {
      setDataState((prev) => args[0](prev));
    } else if (typeof args[0] === "string") {
      setDataState((prev) => ({ ...prev, [args[0]]: args[1] }));
    } else {
      setDataState((prev) => ({ ...prev, ...args[0] }));
    }
  };
  return {
    data,
    setData,
    errors: formErrorsOverride,
    processing: false,
    isDirty: false,
    recentlySuccessful: false,
    reset: () => {},
    setDefaults: () => {},
    clearErrors: () => {},
    transform: () => {},
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
    submit: (...a) => submitSpy(...a),
  };
}

const usePageMock = vi.fn();
const toastError = vi.fn();
vi.mock("@/lib/gooeyToast", () => ({
  gooeyToast: { error: (...a) => toastError(...a) },
}));
vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
  useForm: (seed) => useFormFake(seed),
  Head: ({ title }) => <title>{title}</title>,
  Deferred: ({ children, fallback }) => children ?? fallback ?? null,
  WhenVisible: ({ children, fallback }) => children ?? fallback ?? null,
  router: { visit: vi.fn() },
}));

import { FormPageDialog, FormPageContent } from "./FormPage";
import FormInput from "@/Components/FormInput";
import Select from "@/Components/Select";

function basePageProps(overrides = {}) {
  return {
    auth: { user: { id: 1, name: "Tester" } },
    permissions: {},
    ignorePermissionModels: [],
    ...overrides,
  };
}

const Dialog = () => (
  <FormPageDialog name="item" title="Barang" open={true}>
    <FormPageContent value="detail" title="Detail">
      <FormInput name="code" label="Kode" required>
        <input />
      </FormInput>
      <FormInput name="email" label="Surel">
        <input type="email" defaultValue="bukan-surel" />
      </FormInput>
    </FormPageContent>
    <FormPageContent value="stock" title="Stok">
      <FormInput name="uom" label="Satuan">
        <input />
      </FormInput>
    </FormPageContent>
    <FormPageContent value="stock" title="Lainnya" collapsible>
      <FormInput name="note" label="Catatan">
        <input />
      </FormInput>
    </FormPageContent>
  </FormPageDialog>
);

describe("validasi field wajib (V-15)", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    formErrorsOverride = {};
    window.route = (name) => name;
    usePageMock.mockReturnValue({ props: basePageProps() });
  });

  it("Simpan menampilkan pesan di dekat field, fokus ke field pertama, dan tidak mengirim", async () => {
    render(<Dialog />);

    await userEvent.click(
      screen.getByRole("button", { name: "core.form.save" }),
    );

    expect(
      screen.getByText("core.form.validation.required"),
    ).toBeInTheDocument();
    expect(screen.getByText("core.form.validation.format")).toBeInTheDocument();
    expect(screen.getByRole("textbox", { name: /Kode/ })).toHaveFocus();
    expect(toastError).toHaveBeenCalledWith("core.form.validation.summary");
    expect(submitSpy).not.toHaveBeenCalled();
  });

  it("pesan hilang setelah diisi dan form bisa dikirim", async () => {
    render(<Dialog />);
    const save = screen.getByRole("button", { name: "core.form.save" });
    await userEvent.click(save);

    await userEvent.type(screen.getByRole("textbox", { name: /Kode/ }), "A1");
    const email = screen.getByRole("textbox", { name: /Surel/ });
    await userEvent.clear(email);

    await waitFor(() =>
      expect(screen.queryByText("core.form.validation.required")).toBeNull(),
    );
    await userEvent.click(save);
    expect(submitSpy).toHaveBeenCalledTimes(1);
  });

  it.each([
    ["uom", /Satuan/],
    ["note", /Catatan/],
  ])(
    "galat server pada field di tab lain (%s) membuka tab itu dan memfokuskannya",
    async (key, label) => {
      const { rerender } = render(<Dialog />);
      formErrorsOverride = { [key]: "salah" };
      rerender(<Dialog />);

      await waitFor(() =>
        expect(screen.getByRole("textbox", { name: label })).toHaveFocus(),
      );
    },
  );
});

// Select asli mengisi teks inputnya lewat effect sendiri dan tidak memicu event `input`.
describe("validasi field wajib dengan Select asli", () => {
  function SelectDialog() {
    const [value, setValue] = useState(undefined);
    return (
      <FormPageDialog name="item" title="Barang" open={true}>
        <FormPageContent value="detail" title="Detail">
          <FormInput name="priority" label="Prioritas" required>
            <Select
              value={value}
              onValueChange={setValue}
              options={["rendah", "tinggi"]}
            />
          </FormInput>
        </FormPageContent>
      </FormPageDialog>
    );
  }

  beforeEach(() => {
    vi.clearAllMocks();
    formErrorsOverride = {};
    window.route = (name) => name;
    usePageMock.mockReturnValue({ props: basePageProps() });
    window.ResizeObserver = class {
      observe() {}
      unobserve() {}
      disconnect() {}
    };
    Element.prototype.scrollIntoView = () => {};
  });

  it("pesan muncul saat kosong dan hilang setelah opsi dipilih", async () => {
    const user = userEvent.setup({ delay: null });
    render(<SelectDialog />);
    await user.click(screen.getByRole("button", { name: "core.form.save" }));
    expect(
      screen.getByText("core.form.validation.required"),
    ).toBeInTheDocument();

    await user.click(screen.getByRole("textbox", { name: /Prioritas/ }));
    await user.click(await screen.findByText("tinggi"));

    await waitFor(() =>
      expect(screen.queryByText("core.form.validation.required")).toBeNull(),
    );
  });
});
