import { act, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/Layouts/AppLayout", () => ({
  default: ({ children, actions }) => (
    <div>
      <div data-testid="actions">{actions}</div>
      {children}
    </div>
  ),
}));

const canvasProps = {};
vi.mock("@/Components/DashboardCanvas", () => ({
  default: (props) => {
    canvasProps.widgets = props.widgets;
    canvasProps.onChange = props.onChange;
    return (
      <div data-testid="canvas">
        {props.widgets.map((w) => w.ref).join(",")}
      </div>
    );
  },
}));

const reload = vi.fn();
let finishReload = () => {};
let onBefore;
const visit = vi.fn();
vi.mock("@inertiajs/react", () => ({
  Head: ({ title }) => <title>{title}</title>,
  router: {
    reload: (...args) => {
      reload(...args);
      finishReload = args[0]?.onFinish ?? (() => {});
    },
    on: (name, handler) => {
      if (name === "before") onBefore = handler;
      return () => {};
    },
    visit: (...args) => visit(...args),
  },
}));

const post = vi.fn();
vi.mock("axios", () => ({
  default: { post: (...args) => post(...args) },
}));

vi.mock("@/lib/gooeyToast", () => ({
  gooeyToast: { success: vi.fn(), error: vi.fn() },
}));

window.route = (name) => name;

import Dashboard from "./Dashboard";
import { useIsDirtyForm } from "@/Hooks/useIsDirtyForm";

vi.mock("laravel-react-i18n", () => import("@/test-i18n-id"));

const dashboard = (ids) => ({
  title: "Home",
  widgets: ids.map((id) => ({ id, type: "text", children: [] })),
});

describe("Dashboard page", () => {
  beforeEach(() => {
    reload.mockClear();
    post.mockReset();
  });

  it("memuat ulang props dasbor setelah simpan berhasil", async () => {
    post.mockResolvedValue({});
    const user = userEvent.setup();
    await act(async () => {
      render(<Dashboard dashboard={dashboard(["a"])} canEdit />);
    });

    await user.click(screen.getByRole("button", { name: /edit/i }));
    await user.click(screen.getByRole("button", { name: /simpan/i }));

    expect(post).toHaveBeenCalledTimes(1);
    expect(reload).toHaveBeenCalledWith(
      expect.objectContaining({ only: ["dashboard"] }),
    );
  });

  it("menonaktifkan Edit sampai muat ulang selesai", async () => {
    post.mockResolvedValue({});
    const user = userEvent.setup();
    await act(async () => {
      render(<Dashboard dashboard={dashboard(["a"])} canEdit />);
    });

    await user.click(screen.getByRole("button", { name: /edit/i }));
    await user.click(screen.getByRole("button", { name: /simpan/i }));

    expect(screen.getByRole("button", { name: /edit/i })).toBeDisabled();
    await act(async () => finishReload());
    expect(screen.getByRole("button", { name: /edit/i })).toBeEnabled();
  });

  it("tidak memuat ulang bila simpan gagal", async () => {
    post.mockRejectedValue(new Error("gagal"));
    const user = userEvent.setup();
    await act(async () => {
      render(<Dashboard dashboard={dashboard(["a"])} canEdit />);
    });

    await user.click(screen.getByRole("button", { name: /edit/i }));
    await user.click(screen.getByRole("button", { name: /simpan/i }));

    expect(reload).not.toHaveBeenCalled();
  });

  it("memakai id server dari props baru setelah dimuat ulang", async () => {
    const { rerender } = await act(async () =>
      render(<Dashboard dashboard={dashboard(["tmp"])} canEdit />),
    );
    expect(screen.getByTestId("canvas")).toHaveTextContent("tmp");

    await act(async () => {
      rerender(<Dashboard dashboard={dashboard(["real"])} canEdit />);
    });
    expect(screen.getByTestId("canvas")).toHaveTextContent("real");
  });

  it("REP-5: pindah halaman saat susunan belum disimpan memakai dialog Tinggalkan Halaman", async () => {
    const user = userEvent.setup();
    await act(async () => {
      render(<Dashboard dashboard={dashboard(["a"])} canEdit />);
    });
    await user.click(screen.getByRole("button", { name: /edit/i }));
    // Kanvas di-stub: ubah susunan lewat prop yang diterimanya.
    await act(async () => canvasProps.onChange([...canvasProps.widgets]));
    const target = { url: "/items", only: [] };

    let result;
    act(() => {
      result = onBefore({ detail: { visit: target } });
    });

    expect(result).toBe(false);
    expect(useIsDirtyForm.getState().showAlert).toBe(true);
    expect(useIsDirtyForm.getState().saveAsDraft).toBeNull();
    act(() => useIsDirtyForm.getState().leave());
    expect(visit).toHaveBeenCalledWith("/items", target);
  });
});
