import { act, render, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const handlers = {};
const editor = {
  on: (name, handler) => (handlers[name] = handler),
  off: vi.fn(),
  getDirtyCount: vi.fn(() => 0),
};
vi.mock("@grapesjs/react", () => ({ useEditor: () => editor }));
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));
vi.mock("@/lib/gooeyToast", () => ({
  gooeyToast: { success: vi.fn(), error: vi.fn() },
}));

import SaveStatusBadge from "./SaveStatusBadge";

describe("SaveStatusBadge", () => {
  beforeEach(() => {
    Object.keys(handlers).forEach((name) => delete handlers[name]);
    render(<SaveStatusBadge />);
  });

  const trigger = (...names) =>
    act(() => names.forEach((name) => handlers[name]?.()));

  it("tetap gagal sesudah simpan ditolak, walau GrapesJS menutup permintaannya", () => {
    trigger(
      "template:save-start",
      "storage:error:store",
      "storage:end:store",
      "template:save-error",
      "template:save-finish",
    );

    expect(
      screen.getByText("core.printTemplate.editor.status_save_error"),
    ).toBeInTheDocument();
  });

  it("belum tersimpan bila ada perubahan selagi simpan berjalan", () => {
    editor.getDirtyCount.mockReturnValueOnce(1);
    trigger("storage:after:store");

    expect(
      screen.getByText("core.printTemplate.editor.status_not_saved"),
    ).toBeInTheDocument();
  });

  it("tersimpan sesudah simpan otomatis berhasil", () => {
    trigger("storage:after:store", "storage:end:store");

    expect(
      screen.getByText(/core\.printTemplate\.editor\.status_saved/),
    ).toBeInTheDocument();
  });
});
