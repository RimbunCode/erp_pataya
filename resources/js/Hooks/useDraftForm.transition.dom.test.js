import { startTransition, useEffect } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, renderHook } from "@testing-library/react";
import { router } from "@inertiajs/react";
import { useDraftForm } from "./useDraftForm";

vi.mock("@inertiajs/react", async (importOriginal) => ({
  ...(await importOriginal()),
  usePage: () => ({ props: { auth: { user: { id: 1 } } } }),
}));

// useForm ASLI. Inertia menimpa data acuannya dengan data yang sedang tampil setiap kali render, padahal ketikan
// terbaru dari FormTable bisa masih menunggu di dalam transition (temuan QA W15-1 dan W15-2).
describe("useDraftForm dengan perubahan yang masih dalam transition", () => {
  beforeEach(() => localStorage.clear());

  const initial = { qty: 0, note: "", total: 0 };

  it("efek yang menghitung ulang form tidak berputar tanpa akhir", () => {
    const { result } = renderHook(() => {
      const form = useDraftForm("doc", initial, { isCreate: true });
      // Seperti AdditionalDiscount: hitung ulang setiap kali jumlah yang tampil berubah.
      useEffect(() => {
        form.setData((prev) =>
          prev.total === prev.qty * 2 ? prev : { ...prev, total: prev.qty * 2 },
        );
      }, [form.data.qty]);
      return form;
    });

    act(() => {
      result.current.setData("qty", 1);
      startTransition(() => result.current.setData("qty", 12));
    });

    expect(result.current.data).toMatchObject({ qty: 12, total: 24 });
  });

  it("isian lain yang diubah sementara itu tidak membuang ketikan terbaru", () => {
    const { result } = renderHook(() => {
      const form = useDraftForm("doc", initial, { isCreate: true });
      useEffect(() => {
        if (form.data.qty === 1) form.setData("note", "x");
      }, [form.data.qty]);
      return form;
    });

    act(() => {
      result.current.setData("qty", 1);
      startTransition(() => result.current.setData("qty", 12));
    });

    expect(result.current.data).toMatchObject({ qty: 12, note: "x" });
  });

  it("Simpan mengirim ketikan terbaru, bukan yang sedang tampil", () => {
    const post = vi.spyOn(router, "post").mockImplementation(() => {});
    const { result } = renderHook(() => {
      const form = useDraftForm("doc", initial, { isCreate: true });
      useEffect(() => {
        // Versi lama baru saja tampil, transition berisi 12 belum selesai.
        if (form.data.qty === 1) form.post("/doc");
      }, [form.data.qty]);
      return form;
    });

    act(() => {
      result.current.setData("qty", 1);
      startTransition(() => result.current.setData("qty", 12));
    });

    expect(post.mock.calls[0][1]).toMatchObject({ qty: 12 });
  });

  it("reset dan data baru dari luar tetap menang", () => {
    const { result } = renderHook(() =>
      useDraftForm("doc", initial, { isCreate: true }),
    );

    act(() => result.current.setData("qty", 5));
    act(() => {
      result.current.reset();
      result.current.setData((prev) => ({ ...prev, note: "baru" }));
    });

    expect(result.current.data).toEqual({ qty: 0, note: "baru", total: 0 });
  });

  it("reset sebagian isian tidak membuang ketikan isian lain yang masih menunggu", () => {
    const { result } = renderHook(() => {
      const form = useDraftForm("doc", initial, { isCreate: true });
      useEffect(() => {
        if (form.data.qty === 1) form.reset("total");
      }, [form.data.qty]);
      return form;
    });

    act(() => {
      result.current.setData("qty", 1);
      startTransition(() => result.current.setData("qty", 12));
    });

    expect(result.current.data).toMatchObject({ qty: 12, total: 0 });
  });

  it("ketikan sesudah reset tetap menjadi acuan perubahan berikutnya", () => {
    const { result } = renderHook(() =>
      useDraftForm("doc", initial, { isCreate: true }),
    );

    act(() => {
      result.current.reset();
      startTransition(() => result.current.setData("qty", 12));
    });
    act(() => result.current.setData("note", "x"));

    expect(result.current.data).toMatchObject({ qty: 12, note: "x" });
  });
});
