import { describe, expect, it, vi, beforeEach } from "vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { useState } from "react";

// ============================================================================
// FormPage adalah orchestrator utama (675 baris) dengan permukaan mock yang
// sangat besar: useDraftForm (membungkus useForm asli @inertiajs/react),
// usePermission (butuh permissions/auth dari usePage), useDeleteModal
// (zustand -- aman dipakai langsung), AppLayout (chrome app penuh), route()
// global, dan banyak percabangan tombol (submit/cancel/amend/print/email).
//
// Sesuai arahan task: render PARSIAL dengan mock MINIMAL, fokus ke PERILAKU
// KUNCI yang reliable -- bukan cover semua branch (badge status array,
// approval tab, print/email dropdown, dsb sengaja TIDAK dites di sini karena
// menambah kerapuhan tanpa menambah confidence besar pada orchestrator yang
// sudah dijamin oleh test FormChildren/FormPageContent terpisah).
// ============================================================================

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

vi.mock("@/Layouts/AppLayout", () => ({
  default: ({ children, onScroll }) => (
    <div data-testid="app-layout" onScroll={onScroll}>
      {children}
    </div>
  ),
}));

// Fake useForm minimal yang comply dengan shape dipakai useDraftForm.js:
// data/setData/isDirty/processing/errors/reset/setDefaults/clearErrors/
// transform, plus method http (get/post/put/patch/delete/submit). Ini
// menghindari ketergantungan pada internal @inertiajs/react (router client
// nyata, XHR, dsb) yang tidak relevan untuk perilaku FormPage yang diuji.
let formErrorsOverride = {};

function makeFakeUseForm(initialData) {
  return function useFormFake(seed) {
    const [data, setDataState] = useState(seed ?? initialData ?? {});
    const errors = formErrorsOverride;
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
      errors,
      processing: false,
      isDirty: false,
      recentlySuccessful: false,
      progress: null,
      hasErrors: false,
      wasSuccessful: false,
      transform: () => {},
      reset: () => {},
      setDefaults: () => {},
      clearErrors: () => {},
      get: (...a) => routerGetSpy(...a),
      post: (...a) => routerPostSpy(...a),
      put: (...a) => routerPutSpy(...a),
      patch: (...a) => routerPatchSpy(...a),
      delete: (...a) => routerDeleteSpy(...a),
      submit: (...a) => routerSubmitSpy(...a),
    };
  };
}

const routerGetSpy = vi.fn();
const routerPostSpy = vi.fn();
const routerPutSpy = vi.fn();
const routerPatchSpy = vi.fn();
const routerDeleteSpy = vi.fn();
const routerSubmitSpy = vi.fn();
const usePageMock = vi.fn();

vi.mock("@inertiajs/react", () => ({
  usePage: () => usePageMock(),
  useForm: (seed) => makeFakeUseForm()(seed),
  Head: ({ title }) => <title>{title}</title>,
  Deferred: ({ children, fallback }) => children ?? fallback ?? null,
  WhenVisible: ({ children, fallback }) => children ?? fallback ?? null,
  router: { visit: vi.fn() },
}));

import { FormPage, FormPageContent } from "./FormPage";

function basePageProps(overrides = {}) {
  return {
    purchaseOrder: {},
    auth: { user: { id: 1, name: "Tester" } },
    permissions: {},
    ignorePermissionModels: [],
    model: "PurchaseOrder",
    translateKey: "purchaseOrder",
    prints: [],
    emailTemplates: [],
    ...overrides,
  };
}

describe("FormPage", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    formErrorsOverride = {};
    window.route = (name, params) =>
      params ? `${name}/${JSON.stringify(params)}` : name;
    usePageMock.mockReturnValue({ props: basePageProps() });
  });

  it("mode create: merender title dari translateKey (t(`${translateKey}.new`)) dan children FormPageContent", () => {
    render(
      <FormPage name="purchaseOrder" isCreate>
        <FormPageContent value="detail" title="Detail">
          <p>Konten form</p>
        </FormPageContent>
      </FormPage>,
    );

    expect(
      screen.getByRole("heading", { name: "purchaseOrder.new" }),
    ).toBeInTheDocument();
    expect(screen.getByText("Konten form")).toBeInTheDocument();
  });

  it("mode create: tombol Simpan tampil untuk izin create saja, tanpa write", () => {
    usePageMock.mockReturnValue({
      props: basePageProps({
        permissions: {
          PurchaseOrder: {
            0: { r1: { only_creator: false, permissions: { create: true } } },
          },
        },
      }),
    });

    render(
      <FormPage name="purchaseOrder" isCreate>
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );

    expect(
      screen.getByRole("button", { name: "core.form.save" }),
    ).toBeInTheDocument();
  });

  it.each([
    ["kosong, izin biasa", null, false, true],
    ["kosong, izin data sendiri", null, true, false],
    ["pengguna lain", 2, false, false],
    ["tidak dikirim", undefined, false, false],
  ])(
    "pembuat %s: tombol Ajukan sesuai (QA RT35A-5)",
    (_label, createdById, onlyCreator, shown) => {
      usePageMock.mockReturnValue({
        props: basePageProps({
          model: "Asset",
          translateKey: "asset.asset",
          asset: {
            id: "a-1",
            code: "AST-1",
            status: ["draft"],
            created_by_id: createdById,
          },
          permissions: {
            Asset: {
              0: {
                r1: {
                  only_creator: onlyCreator,
                  permissions: { submit: true },
                },
              },
            },
          },
        }),
      });

      render(
        <FormPage name="asset" submitable>
          <FormPageContent value="detail" title="Detail">
            <p>x</p>
          </FormPageContent>
        </FormPage>,
      );

      expect(
        screen.queryAllByRole("button", { name: "core.form.submit" }),
      ).toHaveLength(shown ? 1 : 0);
    },
  );

  it.each([
    ["active", "core.form.cancel_document", "core.form.amend"],
    ["canceled", "core.form.amend", "core.form.cancel_document"],
  ])(
    "halaman Aset berstatus %s menampilkan %s (asset-cancel-and-purchase-return 1)",
    (status, shown, hidden) => {
      usePageMock.mockReturnValue({
        props: basePageProps({
          model: "Asset",
          translateKey: "asset.asset",
          asset: {
            id: "a-1",
            code: "AST-1",
            status: [status],
            submitted_at: "2026-12-21",
            canCancel: status === "active",
            created_by_id: 1,
          },
          permissions: {
            Asset: {
              0: {
                r1: {
                  only_creator: false,
                  permissions: { cancel: true, amend: true },
                },
              },
            },
          },
        }),
      });

      render(
        <FormPage name="asset" submitable>
          <FormPageContent value="detail" title="Detail">
            <p>x</p>
          </FormPageContent>
        </FormPage>,
      );

      expect(screen.getByRole("button", { name: shown })).toBeInTheDocument();
      expect(
        screen.queryByRole("button", { name: hidden }),
      ).not.toBeInTheDocument();
    },
  );

  it("Batal pada dokumen completed yang boleh dibatalkan membuka konfirmasi (T-INV-8)", async () => {
    usePageMock.mockReturnValue({
      props: basePageProps({
        purchaseOrder: {
          id: "po-1",
          code: "PO-0001",
          status: ["completed"],
          submitted_at: "2026-12-21",
          canCancel: true,
          created_by_id: 1,
        },
        permissions: {
          PurchaseOrder: {
            0: { r1: { only_creator: false, permissions: { cancel: true } } },
          },
        },
      }),
    });

    render(
      <FormPage name="purchaseOrder" submitable>
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );
    await userEvent.click(
      screen.getByRole("button", { name: "core.form.cancel_document" }),
    );

    expect(
      await screen.findByText("core.form.confirmation_cancel.title"),
    ).toBeInTheDocument();
  });

  it("Batal memakai id dokumen yang baru disimpan tanpa muat ulang (RT30D-2)", async () => {
    // Elemen baru tiap render: elemen yang sama membuat React melewati render ulang.
    const page = (isCreate) => (
      <FormPage name="purchaseOrder" submitable isCreate={isCreate}>
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>
    );
    const { rerender } = render(page(true));
    usePageMock.mockReturnValue({
      props: basePageProps({
        purchaseOrder: {
          id: "po-1",
          code: "PO-0001",
          status: ["completed"],
          submitted_at: "2026-12-21",
          canCancel: true,
          created_by_id: 1,
        },
        permissions: {
          PurchaseOrder: {
            0: { r1: { only_creator: false, permissions: { cancel: true } } },
          },
        },
      }),
    });
    rerender(page(false));

    await userEvent.click(
      screen.getByRole("button", { name: "core.form.cancel_document" }),
    );
    await userEvent.click(
      await screen.findByRole("button", {
        name: "core.form.confirmation_cancel.submit",
      }),
    );

    expect(routerPutSpy.mock.calls[0][0]).toBe('purchaseOrders.cancel/"po-1"');
  });

  it("submitWarning tampil pada dialog konfirmasi pengajuan tanpa menghalangi pengajuan", async () => {
    usePageMock.mockReturnValue({
      props: basePageProps({
        quotation: {
          id: "q-1",
          code: "QUO-1",
          status: ["draft"],
          created_by_id: 1,
        },
        permissions: {
          PurchaseOrder: {
            0: {
              r1: {
                only_creator: false,
                permissions: { submit: true, write: true },
              },
            },
          },
        },
      }),
    });

    render(
      <FormPage name="quotation" submitable submitWarning="sudah lewat">
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );
    await userEvent.click(
      screen.getByRole("button", { name: "core.form.submit" }),
    );

    expect(await screen.findByRole("alert")).toHaveTextContent("sudah lewat");
    expect(
      screen.getByRole("button", {
        name: "core.form.confirmation_submit.submit",
      }),
    ).toBeEnabled();
  });

  it.each([
    ["rejected", true],
    ["submitted", false],
  ])("dokumen %s: alasan penolakan tampil = %s", (status, shown) => {
    usePageMock.mockReturnValue({
      props: basePageProps({
        purchaseOrder: {
          id: "po-1",
          code: "PO-0001",
          status: [status],
          approvalable: {
            steps: [
              { status: "approved", notes: "OK, lanjut" },
              { status: "rejected", notes: "Harga salah" },
            ],
          },
        },
      }),
    });

    render(
      <FormPage name="purchaseOrder">
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );

    expect(screen.queryByText(/Harga salah/) !== null).toBe(shown);
    expect(screen.queryByText(/OK, lanjut/)).toBeNull();
  });

  it("mode edit: title fallback ke defaultData.code ketika tidak ada templateLink", () => {
    usePageMock.mockReturnValue({
      props: basePageProps({
        purchaseOrder: { id: 5, code: "PO-005" },
      }),
    });

    render(
      <FormPage name="purchaseOrder">
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );

    expect(screen.getByRole("heading", { name: "PO-005" })).toBeInTheDocument();
  });

  it("submit create memanggil form.post ke route `${name}.store` (pluralized)", async () => {
    const user = userEvent.setup({ delay: null });
    render(
      <FormPage name="purchaseOrder" isCreate>
        <FormPageContent value="detail" title="Detail">
          <button type="submit">Simpan</button>
        </FormPageContent>
      </FormPage>,
    );

    await user.click(screen.getByRole("button", { name: "Simpan" }));

    expect(routerPostSpy).toHaveBeenCalledTimes(1);
    expect(routerPostSpy.mock.calls[0][0]).toBe("purchaseOrders.store");
  });

  it("submit edit memanggil form.put ke route `${name}.update` dengan primaryKey id", async () => {
    usePageMock.mockReturnValue({
      props: basePageProps({
        purchaseOrder: { id: 42, code: "PO-042" },
      }),
    });
    const user = userEvent.setup({ delay: null });
    render(
      <FormPage name="purchaseOrder">
        <FormPageContent value="detail" title="Detail">
          <button type="submit">Simpan</button>
        </FormPageContent>
      </FormPage>,
    );

    await user.click(screen.getByRole("button", { name: "Simpan" }));

    expect(routerPutSpy).toHaveBeenCalledTimes(1);
    const [calledPath] = routerPutSpy.mock.calls[0];
    expect(calledPath).toBe("purchaseOrders.update/42");
  });

  it("form bersih (tanpa errors) tidak menampilkan blok pesan error", () => {
    usePageMock.mockReturnValue({
      props: basePageProps({ purchaseOrder: { id: 1, code: "PO-001" } }),
    });

    render(
      <FormPage name="purchaseOrder">
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );

    expect(
      screen.queryByText("core.form.errors.title"),
    ).not.toBeInTheDocument();
  });

  it("form.errors terisi menampilkan blok 'core.form.errors.title' beserta daftar pesan", () => {
    formErrorsOverride = { code: "Kode wajib diisi" };
    usePageMock.mockReturnValue({
      props: basePageProps({ purchaseOrder: { id: 1, code: "PO-001" } }),
    });

    render(
      <FormPage name="purchaseOrder">
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );

    expect(screen.getByText("core.form.errors.title")).toBeInTheDocument();
    expect(screen.getByText("Kode wajib diisi")).toBeInTheDocument();
  });

  it("badge dan controls custom dirender di header", () => {
    render(
      <FormPage
        name="purchaseOrder"
        isCreate
        badge={<span>Badge Custom</span>}
        controls={<button type="button">Kontrol Custom</button>}
      >
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );

    expect(screen.getByText("Badge Custom")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Kontrol Custom" }),
    ).toBeInTheDocument();
  });

  it("disabled=true dinormalisasi juga dari defaultData.disabledOn", () => {
    usePageMock.mockReturnValue({
      props: basePageProps({
        purchaseOrder: { id: 1, code: "PO-001", disabledOn: true },
      }),
    });

    render(
      <FormPage name="purchaseOrder">
        <FormPageContent value="detail" title="Detail">
          <p>Konten</p>
        </FormPageContent>
      </FormPage>,
    );

    // Tidak crash dan tetap merender konten -- assertion utama adalah
    // disabled tidak melempar error di seluruh render tree (banner/print/
    // save button ikut kena kondisi disabled tanpa exception).
    expect(screen.getByText("Konten")).toBeInTheDocument();
  });

  it("W5D-48: Ctrl+S pada dokumen baru menyimpan, bukan membuka konfirmasi pengajuan", () => {
    const requestSubmit = vi
      .spyOn(HTMLFormElement.prototype, "requestSubmit")
      .mockImplementation(() => {});
    render(
      <FormPage name="purchaseOrder" submitable isCreate>
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );

    fireEvent.keyDown(window, { key: "s", metaKey: true });

    expect(requestSubmit).toHaveBeenCalledTimes(1);
    expect(
      screen.queryByText("core.form.confirmation_submit.title"),
    ).not.toBeInTheDocument();
    requestSubmit.mockRestore();
  });

  it.each([
    ["popover (daftar LinkModel)", true, 1],
    ["dialog modal", false, 0],
  ])("Ctrl+S saat %s terbuka", (_label, isPopper, calls) => {
    const requestSubmit = vi
      .spyOn(HTMLFormElement.prototype, "requestSubmit")
      .mockImplementation(() => {});
    const overlay = document.createElement("div");
    if (isPopper) overlay.setAttribute("data-radix-popper-content-wrapper", "");
    overlay.innerHTML = '<div role="dialog" data-state="open"></div>';
    document.body.appendChild(overlay);
    render(
      <FormPage name="purchaseOrder" isCreate>
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );

    fireEvent.keyDown(window, { key: "s", ctrlKey: true });

    expect(requestSubmit).toHaveBeenCalledTimes(calls);
    overlay.remove();
    requestSubmit.mockRestore();
  });

  it("Ctrl+S pada draft yang tidak berubah membuka konfirmasi pengajuan", async () => {
    usePageMock.mockReturnValue({
      props: basePageProps({
        purchaseOrder: {
          id: "po-1",
          code: "PO-0001",
          status: ["draft"],
          created_by_id: 1,
        },
      }),
    });
    render(
      <FormPage name="purchaseOrder" submitable>
        <FormPageContent value="detail" title="Detail">
          <p>x</p>
        </FormPageContent>
      </FormPage>,
    );

    fireEvent.keyDown(window, { key: "s", ctrlKey: true });

    expect(
      await screen.findByText("core.form.confirmation_submit.title"),
    ).toBeInTheDocument();
  });

  it("W9C-6: tab kedua muncul tanpa memasang ulang isian tab pertama", () => {
    const page = (withSecondTab) => (
      <FormPage name="purchaseOrder" isCreate>
        <FormPageContent value="detail" title="Detail">
          <input aria-label="tetap" />
        </FormPageContent>
        {withSecondTab && (
          <FormPageContent value="lain" title="Lain">
            <p>x</p>
          </FormPageContent>
        )}
      </FormPage>
    );
    const { rerender } = render(page(false));
    const input = screen.getByLabelText("tetap");
    input.focus();

    rerender(page(true));

    expect(screen.getByLabelText("tetap")).toBe(input);
    expect(input).toHaveFocus();
  });
});
