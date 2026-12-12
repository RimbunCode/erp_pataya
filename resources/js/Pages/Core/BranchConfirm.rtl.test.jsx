import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

const putMock = vi.fn();
const visitMock = vi.fn();
vi.mock("@inertiajs/react", () => ({
  Head: ({ title }) => <div data-testid="head-title">{title}</div>,
  router: {
    put: (...args) => putMock(...args),
    visit: (...args) => visitMock(...args),
  },
}));

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({
    t: (key, params) =>
      params ? `${key}|${params.target}|${params.current}` : key,
  }),
}));

vi.mock("@/Layouts/AppLayout", () => ({
  default: ({ children }) => (
    <div data-testid="stub-app-layout">{children}</div>
  ),
}));

import BranchConfirm from "./BranchConfirm";

const props = {
  documentBranch: { id: "b-doc", name: "Cabang C" },
  currentBranch: { id: "b-now", name: "Cabang A" },
  redirect: "/sales/orders/1",
};

describe("BranchConfirm", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    window.route = (name, id) => `/${name}/${id ?? ""}`;
  });

  it("menampilkan cabang tujuan dan cabang aktif", () => {
    render(<BranchConfirm {...props} />);

    expect(
      screen.getByText("core.form.branchConfirmMessage|Cabang C|Cabang A"),
    ).toBeInTheDocument();
  });

  it("menekan Pindah dan buka memanggil branch.switch dengan tujuan dokumen", async () => {
    render(<BranchConfirm {...props} />);

    await userEvent.click(
      screen.getByRole("button", { name: "core.form.branchConfirmSwitch" }),
    );

    expect(putMock).toHaveBeenCalledTimes(1);
    expect(putMock.mock.calls[0][0]).toBe("/branch.switch/b-doc");
    expect(putMock.mock.calls[0][1]).toEqual({ redirect: "/sales/orders/1" });
  });

  it("Batal tidak memindahkan cabang", async () => {
    render(<BranchConfirm {...props} />);

    await userEvent.click(
      screen.getByRole("button", { name: "core.form.branchConfirmCancel" }),
    );

    expect(putMock).not.toHaveBeenCalled();
  });
});
