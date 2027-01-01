import { afterEach, describe, expect, it, vi } from "vitest";
import gjsTemplateStorage, {
  storeTemplate,
  templateStorage,
} from "./templateStorage";

const respondWith = (status, body) =>
  vi.stubGlobal(
    "fetch",
    vi.fn(async () => new Response(body, { status })),
  );

describe("templateStorage", () => {
  afterEach(() => vi.unstubAllGlobals());

  it("meneruskan badan penolakan server apa adanya", async () => {
    respondWith(422, '{"errors":{"html":["ditolak"]}}');

    await expect(
      templateStorage.store({ id: 1 }, { urlStore: "/simpan", headers: {} }),
    ).rejects.toBe('{"errors":{"html":["ditolak"]}}');
  });

  it("mengirim data sebagai JSON dan membaca jawabannya", async () => {
    respondWith(200, '{"ok":true}');

    await expect(
      templateStorage.store(
        { id: 1 },
        { urlStore: "/simpan", headers: { A: "b" } },
      ),
    ).resolves.toEqual({ ok: true });
    expect(fetch).toHaveBeenCalledWith(
      "/simpan",
      expect.objectContaining({
        method: "POST",
        headers: { A: "b" },
        body: '{"id":1}',
      }),
    );
  });

  it("melepas penanda simpan sesudah gagal", () => {
    const model = { _isStoring: true };
    const handlers = {};
    gjsTemplateStorage({
      Storage: { add: vi.fn() },
      getModel: () => model,
      on: (name, handler) => (handlers[name] = handler),
    });

    handlers["storage:error:store"]();

    expect(model._isStoring).toBe(false);
  });

  it("mengirim perubahan yang dibuat selagi simpan berjalan", () => {
    vi.useFakeTimers();
    const handlers = {};
    const store = vi.fn().mockResolvedValue({});
    let dirty = 1;
    gjsTemplateStorage({
      Storage: { add: vi.fn() },
      on: (name, handler) => (handlers[name] = handler),
      getDirtyCount: () => dirty,
      store,
    });

    handlers["storage:after:store"]();
    vi.runAllTimers();
    expect(store).toHaveBeenCalledTimes(1);

    dirty = 0;
    handlers["storage:after:store"]();
    vi.runAllTimers();
    expect(store).toHaveBeenCalledTimes(1);
    vi.useRealTimers();
  });

  it("mengulang simpan yang dilewati karena simpan otomatis berjalan", async () => {
    const store = vi
      .fn()
      .mockResolvedValueOnce(undefined)
      .mockResolvedValueOnce({ pages: [] });

    await storeTemplate({ store }, 0);

    expect(store).toHaveBeenCalledTimes(2);
  });

  it("gagal bila simpan sebelumnya tidak pernah selesai", async () => {
    const store = vi.fn().mockResolvedValue(undefined);

    const trigger = vi.fn();

    await expect(storeTemplate({ store, trigger }, 0, 3)).rejects.toThrow();
    expect(trigger).toHaveBeenCalledWith(
      "storage:error:store",
      expect.any(Error),
    );
    expect(store).toHaveBeenCalledTimes(3);
  });
});
