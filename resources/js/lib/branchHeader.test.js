import { beforeEach, describe, expect, it, vi } from "vitest";

let navigateHandler = null;
let successHandler = null;
let requestHandler = null;
const offNavigate = vi.fn();
const offRequest = vi.fn();

vi.mock("@inertiajs/react", () => ({
  router: {
    on: (event, handler) => {
      if (event === "navigate") {
        navigateHandler = handler;
      }
      if (event === "success") {
        successHandler = handler;
      }
      return offNavigate;
    },
  },
  http: {
    onRequest: (handler) => {
      requestHandler = handler;
      return offRequest;
    },
  },
}));

const {
  BRANCH_HEADER,
  setActiveBranchId,
  setupBranchHeader,
  withBranchHeader,
} = await import("./branchHeader.js");

describe("branchHeader", () => {
  beforeEach(() => {
    setActiveBranchId(null);
  });

  it("menambah X-Branch-Id hanya pada permintaan ubah data", () => {
    setActiveBranchId("branch-a");
    expect(withBranchHeader("post", { a: "1" })).toEqual({
      a: "1",
      [BRANCH_HEADER]: "branch-a",
    });
    expect(withBranchHeader("DELETE", {})[BRANCH_HEADER]).toBe("branch-a");
    expect(withBranchHeader("get", {})[BRANCH_HEADER]).toBeUndefined();
  });

  it("tidak mengirim header bila cabang tidak diketahui", () => {
    expect(withBranchHeader("post", {})[BRANCH_HEADER]).toBeUndefined();
  });

  it("memperbarui cabang saat navigasi dan melepas listener saat teardown", () => {
    const teardown = setupBranchHeader({ activeBranchId: "branch-a" });
    expect(requestHandler({ method: "post", headers: {} }).headers).toEqual({
      [BRANCH_HEADER]: "branch-a",
    });

    navigateHandler({
      detail: { page: { props: { activeBranchId: "branch-b" } } },
    });
    expect(
      requestHandler({ method: "put", headers: {} }).headers[BRANCH_HEADER],
    ).toBe("branch-b");

    successHandler({
      detail: { page: { props: { activeBranchId: "branch-c" } } },
    });
    expect(
      requestHandler({ method: "put", headers: {} }).headers[BRANCH_HEADER],
    ).toBe("branch-c");

    teardown();
    expect(offNavigate).toHaveBeenCalled();
    expect(offRequest).toHaveBeenCalled();
  });
});

describe("staleTabMessage", () => {
  it("memakai pesan server hanya untuk 409", async () => {
    const { staleTabMessage } = await import("./branchHeader");
    const error = (status) => ({
      response: { status, data: { message: "Muat ulang halaman." } },
    });

    expect(staleTabMessage(error(409), "Gagal")).toBe("Muat ulang halaman.");
    expect(staleTabMessage(error(500), "Gagal")).toBe("Gagal");
    expect(staleTabMessage(new Error("network"), "Gagal")).toBe("Gagal");
  });
});
