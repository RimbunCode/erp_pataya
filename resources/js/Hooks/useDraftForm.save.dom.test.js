import { describe, expect, it, vi } from "vitest";
import { act, renderHook } from "@testing-library/react";
import { router } from "@inertiajs/react";
import { useDraftForm } from "./useDraftForm";

vi.mock("@inertiajs/react", async (importOriginal) => ({
  ...(await importOriginal()),
  usePage: () => ({ props: { auth: { user: { id: 1 } } } }),
}));

// useForm ASLI: hanya request-nya yang dipalsukan.
describe("useDraftForm sesudah Simpan (T-CHAIN-D)", () => {
  const visits = [];
  ["visit", "post", "put"].forEach((method) =>
    vi.spyOn(router, method).mockImplementation((...args) => {
      visits.push(args.at(-1));
    }),
  );

  const save = async (props) => {
    const options = visits.at(-1);
    await act(async () => {
      options.onBefore?.({});
      options.onStart?.({});
      props();
      await options.onSuccess({ props: { doc: props.value } });
      options.onFinish?.({});
    });
  };

  it.each([
    ["create lalu pindah ke rincian", true],
    ["ubah dokumen", false],
  ])("%s: tidak lagi dirty", async (_, isCreate) => {
    const initial = isCreate
      ? { items: [], note: "" }
      : { id: 7, items: [], note: "" };
    const { result, rerender } = renderHook(
      (p) => useDraftForm("doc", p.initial, { isCreate: p.isCreate }),
      { initialProps: { initial, isCreate } },
    );
    act(() =>
      result.current.setData({
        ...initial,
        note: "x",
        items: [{ qty: 1 }],
        feOnly: true,
      }),
    );
    expect(result.current.isDirty).toBe(true);
    act(() => result.current.post("/doc"));

    const fresh = {
      id: 7,
      code: "DRAFT/1",
      note: "x",
      items: [{ id: 1, qty: 1, amount: 5 }],
    };
    const swap = () => rerender({ initial: fresh, isCreate: false });
    swap.value = fresh;
    await save(swap);

    expect(result.current.data.items).toEqual(fresh.items);
    expect(result.current.isDirty).toBe(false);
  });
});
