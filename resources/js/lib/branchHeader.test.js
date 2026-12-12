import { beforeEach, describe, expect, it, vi } from "vitest";

let navigateHandler = null;
let requestHandler = null;
const offNavigate = vi.fn();
const offRequest = vi.fn();

vi.mock("@inertiajs/react", () => ({
  router: {
    on: (event, handler) => {
      if (event === "navigate") {
        navigateHandler = handler;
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

const infoMock = vi.fn();
vi.mock("@/lib/gooeyToast", () => ({ gooeyToast: { info: infoMock } }));

const {
  BRANCH_HEADER,
  setActiveBranchId,
  setupBranchHeader,
  withBranchHeader,
} = await import("./branchHeader.js");

describe("branchHeader", () => {
  beforeEach(() => {
    infoMock.mockClear();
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

  it("memperbarui cabang saat navigasi dan menampilkan pemberitahuan sekali", () => {
    const teardown = setupBranchHeader({
      activeBranchId: "branch-a",
      branchFollowNotice: "Pindah ke A",
    });
    expect(infoMock).toHaveBeenCalledTimes(1);
    expect(requestHandler({ method: "post", headers: {} }).headers).toEqual({
      [BRANCH_HEADER]: "branch-a",
    });

    navigateHandler({
      detail: {
        page: {
          props: {
            activeBranchId: "branch-b",
            branchFollowNotice: "Pindah ke A",
          },
        },
      },
    });
    expect(infoMock).toHaveBeenCalledTimes(1);
    expect(
      requestHandler({ method: "put", headers: {} }).headers[BRANCH_HEADER],
    ).toBe("branch-b");

    navigateHandler({
      detail: {
        page: {
          props: { activeBranchId: "branch-b", branchFollowNotice: null },
        },
      },
    });
    navigateHandler({
      detail: {
        page: {
          props: {
            activeBranchId: "branch-b",
            branchFollowNotice: "Pindah ke A",
          },
        },
      },
    });
    expect(infoMock).toHaveBeenCalledTimes(2);

    teardown();
    expect(offNavigate).toHaveBeenCalled();
    expect(offRequest).toHaveBeenCalled();
  });
});
